<?php

namespace App\Http\Controllers;

use App\Services\SocialMediaTemplateService;
use App\Services\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class WriterAnniversaryController extends Controller
{
    public function update(Request $request, TenantContext $tenant)
    {
        $tenant->authorize(['owner', 'admin']);
        $agent = $tenant->agent();
        abort_unless($agent->writerAnniversaryAvailable(), 404);

        $data = $request->validate([
            'enabled' => ['nullable', 'boolean'],
            'posting_time' => ['required', 'date_format:H:i'],
            'timezone' => ['required', 'timezone'],
        ]);
        $enabled = $request->boolean('enabled');
        if ($enabled && ! $agent->channelConnections()
            ->whereIn('provider', SocialMediaTemplateService::PROVIDERS)
            ->where('status', 'active')->get()->contains->isActive()) {
            throw ValidationException::withMessages([
                'enabled' => 'Connect at least one active social account before enabling Writer Anniversary.',
            ]);
        }

        $agent->writerAnniversarySchedule()->updateOrCreate([], [
            'enabled' => $enabled,
            'posting_time' => $data['posting_time'],
            'timezone' => $data['timezone'],
            'last_error' => null,
        ]);

        return back()->with('social_success', $enabled
            ? 'Writer Anniversary is enabled. A post will be prepared every day at the selected time.'
            : 'Writer Anniversary is disabled.');
    }
}
