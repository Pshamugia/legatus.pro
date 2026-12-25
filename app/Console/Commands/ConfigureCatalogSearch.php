<?php

namespace App\Console\Commands;

use App\Models\Agent;
use Illuminate\Console\Command;

class ConfigureCatalogSearch extends Command
{
    protected $signature = 'legatus:catalog-search-policy
        {agent : Agent ID, slug, or exact business name}
        {--disable-sku-lookup : Prevent customer searches from matching product SKU or numeric technical identifiers}
        {--allow-sku-lookup : Restore the default SKU lookup behavior}';

    protected $description = 'Configure tenant-scoped catalog search behavior';

    public function handle(): int
    {
        if ($this->option('disable-sku-lookup') === $this->option('allow-sku-lookup')) {
            $this->error('Choose exactly one of --disable-sku-lookup or --allow-sku-lookup.');

            return self::FAILURE;
        }

        $agent = $this->resolveAgent((string) $this->argument('agent'));
        if (! $agent) {
            $this->error('No unique agent matched the supplied ID, slug, or business name.');

            return self::FAILURE;
        }

        $allow = (bool) $this->option('allow-sku-lookup');
        $settings = (array) $agent->settings;
        data_set($settings, 'catalog_search.allow_sku_lookup', $allow);
        $agent->update(['settings' => $settings]);

        $this->info($allow
            ? "SKU lookup enabled for agent {$agent->id}."
            : "SKU lookup disabled for agent {$agent->id}; verified numeric titles and publication years remain searchable.");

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
