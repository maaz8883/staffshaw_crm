<?php

namespace App\Console\Commands;

use App\Models\Brand;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Creates (or replaces) the website lead-intake key for a brand.
 * The key is shown once; only its SHA-256 hash is stored. Replacing it stops the old key.
 *
 *   php artisan brand:lead-key --list
 *   php artisan brand:lead-key 3
 */
class BrandLeadKey extends Command
{
    protected $signature = 'brand:lead-key {brand? : Brand id} {--list : List brands and whether they have a key}';

    protected $description = 'Create the lead-intake key a brand website uses to send form leads to the CRM';

    public function handle(): int
    {
        if ($this->option('list') || ! $this->argument('brand')) {
            $this->table(
                ['ID', 'Brand', 'Website', 'Has key'],
                Brand::query()->orderBy('id')->get()->map(fn (Brand $b) => [
                    $b->id, $b->name, $b->website, $b->getRawOriginal('lead_key_hash') ? 'yes' : 'no',
                ])
            );
            $this->line('Create a key with: php artisan brand:lead-key <id>');

            return self::SUCCESS;
        }

        $brand = Brand::query()->find($this->argument('brand'));
        if (! $brand) {
            $this->error('Brand not found.');

            return self::FAILURE;
        }

        if ($brand->getRawOriginal('lead_key_hash') && ! $this->confirm("{$brand->name} already has a key. Replace it? The old key stops working.")) {
            return self::SUCCESS;
        }

        $key = 'blk_'.Str::random(40);
        $brand->forceFill(['lead_key_hash' => hash('sha256', $key)])->save();

        $this->info("Lead-intake key for {$brand->name} (shown once — put it in the brand site's .env):");
        $this->line("CRM_LEAD_KEY={$key}");

        return self::SUCCESS;
    }
}
