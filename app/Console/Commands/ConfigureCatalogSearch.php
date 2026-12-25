<?php

namespace App\Console\Commands;

use App\Models\Agent;
use Illuminate\Console\Command;

class ConfigureCatalogSearch extends Command
{
    protected $signature = 'legatus:catalog-search-policy
        {agent : Agent ID, slug, or exact business name}
        {--disable-numeric-identifiers : Prevent bare numbers from matching SKU, external IDs or URL suffixes}
        {--allow-numeric-identifiers : Restore the default numeric SKU/identifier lookup behavior}';

    protected $description = 'Configure tenant-scoped catalog search behavior';

    public function handle(): int
    {
        if ($this->option('disable-numeric-identifiers') === $this->option('allow-numeric-identifiers')) {
            $this->error('Choose exactly one of --disable-numeric-identifiers or --allow-numeric-identifiers.');

            return self::FAILURE;
        }

        $agent = $this->resolveAgent((string) $this->argument('agent'));
        if (! $agent) {
            $this->error('No unique agent matched the supplied ID, slug, or business name.');

            return self::FAILURE;
        }

        $allow = (bool) $this->option('allow-numeric-identifiers');
        $settings = (array) $agent->settings;
        data_set($settings, 'catalog_search.allow_numeric_identifiers', $allow);
        $agent->update(['settings' => $settings]);

        $this->info($allow
            ? "Numeric identifier search enabled for agent {$agent->id}."
            : "Numeric identifier search disabled for agent {$agent->id}; verified numeric titles and publication years remain searchable.");

        return self::SUCCESS;
    }

    private function resolveAgent(string $reference): ?Agent
    {
        if (ctype_digit($reference)) {
            return Agent::query()->find((int) $reference);
        }

        $matches = Agent::query()
            ->where('slug', $reference)
            ->orWhere('business_name', $reference)
            ->limit(2)
            ->get();

        return $matches->count() === 1 ? $matches->first() : null;
    }
}
