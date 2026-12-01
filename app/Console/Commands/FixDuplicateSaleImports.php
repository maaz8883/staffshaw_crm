<?php

namespace App\Console\Commands;

use App\Models\Sale;
use App\Models\User;
use App\Models\UserActivityLog;
use App\Services\ActivityLogger;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Fix sheets imported multiple times when Order Date had no year
 * (e.g. "1st August" → current year). Dedupes + moves survivors to the correct year.
 *
 * Example (dry-run):
 *   php artisan crm:fix-duplicate-sale-imports --month=8 --wrong-year=2026 --correct-year=2024
 *
 * Apply:
 *   php artisan crm:fix-duplicate-sale-imports --month=8 --wrong-year=2026 --correct-year=2024 --apply
 */
class FixDuplicateSaleImports extends Command
{
    protected $signature = 'crm:fix-duplicate-sale-imports
        {--month=8 : Month of the bad import (1-12)}
        {--wrong-year= : Year wrongly assigned (default: current year)}
        {--correct-year=2024 : Year dates should be}
        {--apply : Delete duplicates and fix years (default only lists)}';

    protected $description = 'Remove duplicate imported sales for a month/year and fix sale_date year';

    public function handle(): int
    {
        $month = (int) $this->option('month');
        $wrongYear = (int) ($this->option('wrong-year') ?: now()->year);
        $correctYear = (int) $this->option('correct-year');
        $apply = (bool) $this->option('apply');

        if ($month < 1 || $month > 12) {
            $this->error('month must be 1–12');

            return self::FAILURE;
        }
        if ($wrongYear < 2000 || $correctYear < 2000) {
            $this->error('years look invalid');

            return self::FAILURE;
        }

        $sales = Sale::query()
            ->whereMonth('sale_date', $month)
            ->whereYear('sale_date', $wrongYear)
            ->orderBy('id')
            ->get();

        if ($sales->isEmpty()) {
            $this->info("No sales found for {$wrongYear}-".str_pad((string) $month, 2, '0', STR_PAD_LEFT).'.');

            return self::SUCCESS;
        }

        $groups = [];
        foreach ($sales as $sale) {
            $key = $this->fingerprint($sale);
            $groups[$key][] = $sale;
        }

        $keepIds = [];
        $deleteIds = [];
        $dupGroups = 0;
        foreach ($groups as $members) {
            /** @var list<Sale> $members */
            usort($members, fn (Sale $a, Sale $b) => $a->id <=> $b->id);
            $keepIds[] = $members[0]->id;
            if (count($members) > 1) {
                $dupGroups++;
                foreach (array_slice($members, 1) as $extra) {
                    $deleteIds[] = $extra->id;
                }
            }
        }

        $this->table(
            ['Metric', 'Count'],
            [
                ['Sales in wrong period', $sales->count()],
                ['Unique fingerprints', count($groups)],
                ['Groups with duplicates', $dupGroups],
                ['Would keep', count($keepIds)],
                ['Would delete', count($deleteIds)],
                ['Would redate to '.$correctYear, count($keepIds)],
            ]
        );

        if (! $apply) {
            $this->warn('Dry-run only. Re-run with --apply to delete duplicates and fix years.');
            if ($deleteIds !== []) {
                $this->line('Sample delete IDs: '.implode(', ', array_slice($deleteIds, 0, 20)).(count($deleteIds) > 20 ? '…' : ''));
            }

            return self::SUCCESS;
        }

        $actor = User::query()->orderBy('id')->first();
        $deleted = 0;
        $redated = 0;

        DB::transaction(function () use ($deleteIds, $keepIds, $month, $correctYear, $actor, &$deleted, &$redated) {
            foreach (array_chunk($deleteIds, 100) as $chunk) {
                $chunkSales = Sale::query()->whereIn('id', $chunk)->get();
                foreach ($chunkSales as $sale) {
                    if ($actor) {
                        ActivityLogger::log(
                            $actor,
                            UserActivityLog::TYPE_SALE_DELETED,
                            "Cleanup deleted duplicate import sale \"{$sale->title}\" (#{$sale->id})",
                            ['sale_id' => $sale->id, 'amount' => $sale->amount, 'cleanup' => true]
                        );
                    }
                    $sale->delete();
                    $deleted++;
                }
            }

            $keepers = Sale::query()->whereIn('id', $keepIds)->get();
            foreach ($keepers as $sale) {
                $day = (int) $sale->sale_date->day;
                $newDate = Carbon::create($correctYear, $month, min($day, Carbon::create($correctYear, $month, 1)->daysInMonth))->toDateString();
                if ($sale->sale_date->toDateString() !== $newDate) {
                    $sale->update(['sale_date' => $newDate]);
                    $redated++;
                }
            }
        });

        $this->info("Deleted {$deleted} duplicate sale(s). Redated {$redated} sale(s) to {$correctYear}.");

        return self::SUCCESS;
    }

    private function fingerprint(Sale $sale): string
    {
        $day = $sale->sale_date?->format('d') ?? '';

        return implode('|', [
            (string) ($sale->brand_id ?? 0),
            Str::lower(trim((string) $sale->client_name)),
            Str::lower(trim((string) $sale->title)),
            number_format((float) $sale->amount, 2, '.', ''),
            number_format((float) $sale->received_amount, 2, '.', ''),
            $day,
            (string) ($sale->sale_type ?? ''),
        ]);
    }
}
