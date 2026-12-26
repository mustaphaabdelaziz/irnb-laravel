<?php

namespace App\Http\Controllers;

use App\Models\Service;
use App\Models\ServiceTrip;
use App\Services\Services\ServiceLedger;
use App\Services\Services\ServiceLinks;
use App\Support\LedgerCover;
use App\Support\Money;
use App\Support\UiLang;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * A service's trips, recorded by hand (spec 2026-12-25, P1). The price is
 * money: without Finance → view a new trip takes the service's default
 * price and an edit never changes it.
 */
class ServiceTripController extends Controller
{
    public function store(Request $request, Service $service): RedirectResponse
    {
        if (! $service->is_active) {
            return back()->with('error', 'flash.service_inactive');
        }

        $data = $this->validated($request, $service, null);
        $data['price'] ??= $service->default_price;
        $service->trips()->create($data + ['created_by' => $request->user()->id]);

        return back()->with('success', 'flash.service_trip_created');
    }

    public function update(Request $request, Service $service, ServiceTrip $trip, ServiceLedger $ledgers): RedirectResponse
    {
        $data = $this->validated($request, $service, $trip);
        // The service row is locked so a payment can't land between the checks and the write.
        DB::transaction(function () use ($service, $trip, $data, $ledgers) {
            Service::query()->whereKey($service->id)->lockForUpdate()->first();
            $trip->refresh();
            $covered = $ledgers->isCovered($service, $trip);
            // A payment covers it: that payment paid this price (spec 2026-12-25, P3). Date, link, tags and note still change.
            if ($covered && array_key_exists('price', $data) && LedgerCover::cents($data['price']) !== LedgerCover::cents($trip->price)) {
                throw ValidationException::withMessages(['price' => UiLang::get('svc.price_locked_paid')]);
            }
            // Trips are covered oldest first: a later date must not slide a paid trip out of its cover.
            if ($covered && $data['date'] !== $trip->date && ! $ledgers->isCovered($service, $trip, $data['date'])) {
                throw ValidationException::withMessages(['date' => UiLang::get('svc.date_locked_paid')]);
            }
            $trip->update($data);
        });

        return back()->with('success', 'flash.service_trip_updated');
    }

    public function destroy(Service $service, ServiceTrip $trip, ServiceLedger $ledgers): RedirectResponse
    {
        // A counted payment covers it, even partly: it stays (cancel the payment first). P1 left this guard for P3.
        $deleted = DB::transaction(function () use ($service, $trip, $ledgers) {
            Service::query()->whereKey($service->id)->lockForUpdate()->first();
            $trip->refresh();
            if ($ledgers->isCovered($service, $trip)) {
                return false;
            }
            $trip->delete();

            return true;
        });
        if (! $deleted) {
            return back()->with('error', 'flash.service_trip_paid');
        }

        return back()->with('success', 'flash.service_trip_deleted');
    }

    private function validated(Request $request, Service $service, ?ServiceTrip $trip): array
    {
        // An array or other junk must reach the rules as null, not blow up the lookups below.
        $type = is_string($t = $request->input('linked_type')) ? $t : null;
        $rules = [
            'date' => ['required', 'date_format:Y-m-d'],
            'linked_type' => ['nullable', 'string', 'required_with:linked_id', Rule::in(ServiceTrip::LINK_TYPES)],
            'linked_id' => [
                'nullable', 'required_with:linked_type', 'integer',
                function (string $attribute, mixed $value, Closure $fail) use ($type, $trip) {
                    // A trip whose linked item was deleted may still be edited while its link is untouched.
                    if ($trip !== null && $trip->linked_type === $type && (int) $trip->linked_id === (int) $value) {
                        return;
                    }
                    $table = ServiceLinks::TABLES[$type] ?? null;
                    if ($table !== null && ! DB::table($table)->where('id', $value)->exists()) {
                        $fail(UiLang::get('svc.link_missing'));
                    }
                },
                Rule::unique('service_trips', 'linked_id')
                    ->where(fn ($q) => $q->where('service_id', $service->id)->where('linked_type', $type))
                    ->ignore($trip?->id),
            ],
            'branch_id' => ['nullable', 'integer', Rule::exists('branches', 'id')],
            'category_id' => ['nullable', 'integer', Rule::exists('categories', 'id')],
            'group_id' => ['nullable', 'integer', Rule::exists('training_groups', 'id')],
            'note' => ['nullable', 'string', 'max:500'],
        ];
        if (Money::canSee($request->user())) {
            $rules['price'] = ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999.99'];
        }

        $data = $request->validate($rules, ['linked_id.unique' => UiLang::get('svc.link_taken')]);
        $data['linked_type'] ??= null;
        $data['linked_id'] = $data['linked_type'] === null ? null : ($data['linked_id'] ?? null);

        return $data;
    }
}
