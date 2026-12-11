<?php

namespace App\Services\Player;

use App\Models\BranchRegistration;
use App\Models\DocumentType;
use App\Models\Player;
use App\Models\PlayerDocument;
use App\Models\PlayerDocumentFile;
use App\Models\User;
use App\Services\Activity\ActivityAction;
use App\Services\Activity\ActivityRecorder;
use App\Services\Storage\PrivateFileStorage;
use Illuminate\Http\UploadedFile;
use Throwable;

/**
 * Everything that changes a player's documents. The controller validates and
 * checks permissions; this class keeps rows and files in step.
 */
class PlayerDocumentService
{
    public function __construct(private PrivateFileStorage $storage, private RegistrationService $registrations) {}

    /**
     * @param  array{received_at: string, valid_until: ?string, notes: ?string, copies_received?: int}  $receipt
     * @param  list<UploadedFile>  $files
     * @param  BranchRegistration|null  $registration  null: the main one
     */
    public function markReceived(Player $player, DocumentType $type, array $receipt, array $files, ?User $by, ?BranchRegistration $registration = null): PlayerDocument
    {
        $document = PlayerDocument::create([
            'player_id' => $player->id,
            'branch_registration_id' => ($registration ?? $this->registrations->primary($player))?->id,
            'document_type_id' => $type->id,
            'state' => PlayerDocument::RECEIVED,
            'received_at' => $receipt['received_at'],
            'valid_until' => $type->validUntilFor($receipt['received_at'], $receipt['valid_until']),
            'copies_received' => $receipt['copies_received'] ?? $type->copies,
            'notes' => $receipt['notes'],
            'recorded_by_user_id' => $by?->id,
        ]);

        $attached = $this->storeFiles($document, $files, $by);

        ActivityRecorder::record($by, ActivityAction::DOCUMENT_RECEIVED, $document);
        $this->recordUpload($document, $attached, $by);

        return $document;
    }

    /**
     * Renewal moves the dates forward on the same row. Earlier files stay
     * attached, with their upload dates, as the document's history.
     *
     * @param  array{received_at: string, valid_until: ?string, notes: ?string, copies_received?: int}  $receipt
     * @param  list<UploadedFile>  $files
     */
    public function renew(PlayerDocument $document, array $receipt, array $files, ?User $by): void
    {
        $document->update([
            'received_at' => $receipt['received_at'],
            'valid_until' => $document->type->validUntilFor($receipt['received_at'], $receipt['valid_until']),
            'copies_received' => $receipt['copies_received'] ?? $document->type->copies,
            'notes' => $receipt['notes'],
            'recorded_by_user_id' => $by?->id,
        ]);

        $attached = $this->storeFiles($document, $files, $by);

        ActivityRecorder::record($by, ActivityAction::DOCUMENT_RENEWED, $document);
        $this->recordUpload($document, $attached, $by);
    }

    /**
     * With or without an existing row; a received row keeps its dates and files.
     *
     * @param  BranchRegistration|null  $registration  null: the main one
     */
    public function exempt(Player $player, DocumentType $type, string $reason, ?User $by, ?BranchRegistration $registration = null): PlayerDocument
    {
        $document = PlayerDocument::firstOrNew([
            'player_id' => $player->id,
            'branch_registration_id' => ($registration ?? $this->registrations->primary($player))?->id,
            'document_type_id' => $type->id,
        ]);

        $document->fill([
            'state' => PlayerDocument::EXEMPT,
            'exempt_reason' => $reason,
            'recorded_by_user_id' => $by?->id,
        ])->save();

        ActivityRecorder::record($by, ActivityAction::DOCUMENT_EXEMPTED, $document);

        return $document;
    }

    /** Back to "received" when it had been received; otherwise the row goes. */
    public function unexempt(PlayerDocument $document): void
    {
        if ($document->received_at !== null) {
            $document->update(['state' => PlayerDocument::RECEIVED, 'exempt_reason' => null]);

            return;
        }

        $this->forget($document);
    }

    /**
     * Undo a receipt recorded by mistake: the document is owed again. The row
     * goes with its files; activity is logged from the route (config/activity.php).
     */
    public function unreceive(PlayerDocument $document): void
    {
        $this->forget($document);
    }

    /** Delete the row, its file rows, then the files on disk. */
    private function forget(PlayerDocument $document): void
    {
        $paths = $document->files()->pluck('path');
        $document->files()->delete();
        $document->delete();
        $paths->each(fn (string $path) => $this->storage->delete($path));
    }

    /**
     * Add files to a document: one document_file_uploaded event for the
     * whole request, whatever the number of files.
     *
     * @param  list<UploadedFile>  $files
     */
    public function attach(PlayerDocument $document, array $files, ?User $by): void
    {
        $this->recordUpload($document, $this->storeFiles($document, $files, $by), $by);
    }

    /**
     * @param  list<UploadedFile>  $files
     * @return int how many files were attached
     */
    private function storeFiles(PlayerDocument $document, array $files, ?User $by): int
    {
        foreach ($files as $file) {
            $stored = $this->storage->store($file, PlayerDocument::directoryFor($document->player_id));

            try {
                $document->files()->create([
                    ...$stored,
                    'uploaded_by_user_id' => $by?->id,
                ]);
            } catch (Throwable $e) {
                // Never leave a file on disk that no row points at.
                $this->storage->delete($stored['path']);

                throw $e;
            }
        }

        return count($files);
    }

    /** One event per request that attached files; only the count, never file names. */
    private function recordUpload(PlayerDocument $document, int $count, ?User $by): void
    {
        if ($count > 0) {
            ActivityRecorder::record($by, ActivityAction::DOCUMENT_FILE_UPLOADED, $document, ['count' => $count]);
        }
    }

    public function removeFile(PlayerDocumentFile $file): void
    {
        $path = $file->path;

        $file->delete();
        $this->storage->delete($path);
    }

    /** Rows only — call inside the permanent-deletion transaction. */
    public function purgePlayerRecords(Player $player): void
    {
        PlayerDocumentFile::query()
            ->whereIn('player_document_id', $player->documents()->select('id'))
            ->delete();

        $player->documents()->delete();
    }

    /** The player's whole folder — call after the transaction has committed. */
    public function purgePlayerFiles(int $playerId): void
    {
        $this->storage->deleteDirectory(PlayerDocument::directoryFor($playerId));
    }
}
