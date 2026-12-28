<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * In-place rename mapping for system tag codes (preserving tags.id and all foreign references).
     *
     * @var array<string, array{target: string, system_code: string}>
     */
    private const RENAME_MAP = [
        'CASUAL' => ['target' => 'CAS', 'system_code' => 'CAS'],
        'DAILY_WORKER' => ['target' => 'DW', 'system_code' => 'DW'],
    ];

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasTable('tags')) {
            return;
        }

        DB::transaction(function (): void {
            $hasSystemCode = Schema::hasColumn('tags', 'system_code');
            $hasDeletedAt = Schema::hasColumn('tags', 'deleted_at');

            foreach (self::RENAME_MAP as $sourceCode => $meta) {
                $targetCode = $meta['target'];
                $systemCode = $meta['system_code'];

                $query = DB::table('tags')->where('code', $sourceCode);
                if ($hasSystemCode) {
                    $query->where(function ($sub) use ($systemCode): void {
                        $sub->where('system_code', $systemCode)
                            ->orWhereNull('system_code');
                    });
                }

                $rows = $query->orderBy('id')->get(['id', 'company_id', 'code']);

                foreach ($rows as $row) {
                    $collisionQuery = DB::table('tags')
                        ->where('company_id', $row->company_id)
                        ->where('code', $targetCode)
                        ->where('id', '!=', $row->id);

                    // Query builder does not filter deleted_at, so soft-deleted rows (if present) are automatically checked.
                    $collision = $collisionQuery->first($hasDeletedAt ? ['id', 'code', 'deleted_at'] : ['id', 'code']);

                    if ($collision !== null) {
                        throw new RuntimeException(
                            "Cannot rename tag code [{$sourceCode}] (id={$row->id}) to [{$targetCode}] "
                            ."for company_id={$row->company_id} because another tag "
                            ."(id={$collision->id}, code={$collision->code}) already exists."
                        );
                    }

                    DB::table('tags')
                        ->where('id', $row->id)
                        ->update([
                            'code' => $targetCode,
                            'updated_at' => now(),
                        ]);
                }
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (! Schema::hasTable('tags')) {
            return;
        }

        DB::transaction(function (): void {
            $hasSystemCode = Schema::hasColumn('tags', 'system_code');
            $hasDeletedAt = Schema::hasColumn('tags', 'deleted_at');

            foreach (self::RENAME_MAP as $oldCode => $meta) {
                $currentCode = $meta['target'];
                $systemCode = $meta['system_code'];

                $query = DB::table('tags')->where('code', $currentCode);
                if ($hasSystemCode) {
                    $query->where(function ($sub) use ($systemCode): void {
                        $sub->where('system_code', $systemCode)
                            ->orWhereNull('system_code');
                    });
                }

                $rows = $query->orderBy('id')->get(['id', 'company_id', 'code']);

                foreach ($rows as $row) {
                    $collision = DB::table('tags')
                        ->where('company_id', $row->company_id)
                        ->where('code', $oldCode)
                        ->where('id', '!=', $row->id)
                        ->first($hasDeletedAt ? ['id', 'code', 'deleted_at'] : ['id', 'code']);

                    if ($collision !== null) {
                        throw new RuntimeException(
                            "Cannot revert tag code [{$currentCode}] (id={$row->id}) to [{$oldCode}] "
                            ."for company_id={$row->company_id} because another tag "
                            ."(id={$collision->id}, code={$collision->code}) already exists."
                        );
                    }

                    DB::table('tags')
                        ->where('id', $row->id)
                        ->update([
                            'code' => $oldCode,
                            'updated_at' => now(),
                        ]);
                }
            }
        });
    }
};
