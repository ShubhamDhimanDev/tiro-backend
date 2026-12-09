<?php

namespace App\Console\Commands;

use App\Models\TyreModel;
use App\Support\CatalogText;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Cleans the descriptions already stored on tyre models with
 * {@see CatalogText::cleanDescription()} (the same rules the catalogue import
 * now applies to new rows): literal `\n` line-break codes become paragraph
 * breaks, leftover HTML and entities go, whitespace is collapsed. A
 * description that holds nothing readable becomes null. Safe to re-run: rows
 * that are already clean are left alone.
 *
 * Models are saved one by one (not bulk-updated) so the usual storefront
 * revalidation fires and the cached product pages pick the new text up.
 */
#[Signature('catalog:clean-descriptions {--dry-run : Report what would change without saving anything}')]
#[Description('Clean stored tyre-model descriptions (line-break codes, HTML, stray whitespace)')]
class CleanCatalogDescriptionsCommand extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $checked = 0;
        $changed = 0;

        TyreModel::query()->whereNotNull('description')->orderBy('id')->each(function (TyreModel $model) use ($dryRun, &$checked, &$changed): void {
            $checked++;
            $clean = CatalogText::cleanDescription($model->description);
            if ($clean === $model->description) {
                return;
            }

            $changed++;
            if (! $dryRun) {
                $model->description = $clean;
                $model->save();
            }
        });

        $this->info(($dryRun ? '[dry-run] ' : '')."Checked {$checked} description(s): {$changed} ".($dryRun ? 'would be ' : '').'cleaned.');

        return self::SUCCESS;
    }
}
