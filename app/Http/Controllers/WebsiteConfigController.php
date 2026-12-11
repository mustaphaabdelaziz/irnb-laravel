<?php

namespace App\Http\Controllers;

use App\Http\Requests\WebsiteConfig\UpdateWebsiteConfigRequest;
use App\Models\FiscalYear;
use App\Models\WebsiteConfig;
use App\Services\Finance\SeasonRebucketer;
use App\Support\InstallLink;
use App\Support\Season;
use App\Support\Theme;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class WebsiteConfigController extends Controller
{
    public function show(): Response
    {
        $installUrl = config('nativephp-internal.running') ? null : route('install');

        return Inertia::render('Settings/General', [
            'config' => WebsiteConfig::singleton(),
            'themePresets' => Theme::presetsForFrontend(),
            'defaultTheme' => config('themes.default', 'emerald'),
            // The install link card is web only (the install page 404s on the desktop app).
            'installUrl' => $installUrl,
            'installQrSvg' => $installUrl ? InstallLink::qrSvg($installUrl) : null,
        ]);
    }

    public function update(UpdateWebsiteConfigRequest $request): RedirectResponse
    {
        $config = WebsiteConfig::singleton();

        $validated = $request->validated();
        $validated['last_modified_by_user_id'] = $request->user()?->id;

        // The start month decides which season every transaction belongs to,
        // so changing it re-sorts the books. A closed season's figures are
        // final, so the change waits until every closed season is reopened.
        $startMonthChanges = array_key_exists('seasonStartMonth', $validated['settings'] ?? [])
            && (int) ($validated['settings']['seasonStartMonth'] ?? Season::DEFAULT_START_MONTH) !== Season::startMonth();

        if ($startMonthChanges && FiscalYear::query()->where('status', 'closed')->exists()) {
            throw ValidationException::withMessages([
                'settings.seasonStartMonth' => __('Reopen the closed seasons before changing the season start month.'),
            ]);
        }

        // An emptied short name arrives as null, but the column is NOT NULL.
        // Store it as blank instead — ClubIdentity reads blank as "not set" and
        // shows the neutral default, which is what clearing the field means.
        if (array_key_exists('club_short_name', $validated)) {
            $validated['club_short_name'] = $validated['club_short_name'] ?? '';
        }

        // Settings forms submit a subset of keys; merge into the existing JSON so
        // unrelated keys (currencySymbol, dateFormat, ...) are preserved.
        if (isset($validated['settings']) && is_array($validated['settings'])) {
            $validated['settings'] = array_merge($config->settings ?? [], $validated['settings']);
        }

        // Branding (logo/favicon uploads + the chosen color theme) is merged into
        // the existing JSON so a save from one sub-form never wipes the others.
        $branding = $config->branding ?? [];
        $changed = false;

        foreach (['logo', 'favicon'] as $field) {
            if ($request->hasFile($field)) {
                $path = $request->file($field)->store('branding', 'public');
                // Store a host-relative /media path so the asset resolves on both
                // the web dev server and the desktop app's dynamic-port window.
                $branding[$field] = '/media/'.$path;
                $changed = true;
            }
        }

        if ($request->filled('theme')) {
            $branding['theme'] = $request->input('theme');
            if ($request->input('theme') === 'custom' && Theme::isValidHex($request->input('primary_color'))) {
                $branding['primary'] = '#'.ltrim($request->input('primary_color'), '#');
            }
            $changed = true;
        }

        if ($changed) {
            $validated['branding'] = $branding;
        }

        // These are folded into `branding` above, not real columns.
        unset($validated['theme'], $validated['primary_color']);

        DB::transaction(function () use ($config, $validated, $startMonthChanges) {
            // Saving flushes Season's memo, so the re-sort reads the new month.
            $config->update($validated);

            if ($startMonthChanges) {
                app(SeasonRebucketer::class)->run();
            }
        });

        return back()->with('success', 'flash.configuration_updated');
    }

    /**
     * Persist just the chosen club color. Called the moment a swatch is picked so
     * the selection survives a hard refresh without a separate "Save" click. Kept
     * flash-free to avoid a success toast on every pick.
     */
    public function updateTheme(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'theme' => ['required', 'string', 'max:32'],
            'primary_color' => ['nullable', 'string', 'regex:/^#?[0-9a-fA-F]{6}$/'],
        ]);

        $config = WebsiteConfig::singleton();
        $branding = $config->branding ?? [];
        $branding['theme'] = $validated['theme'];

        if ($validated['theme'] === 'custom' && Theme::isValidHex($validated['primary_color'] ?? null)) {
            $branding['primary'] = '#'.ltrim($validated['primary_color'], '#');
        }

        $config->update([
            'branding' => $branding,
            'last_modified_by_user_id' => $request->user()?->id,
        ]);

        return back(303);
    }
}
