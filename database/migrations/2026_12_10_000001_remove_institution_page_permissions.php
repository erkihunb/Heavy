<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * The Authority's own vehicles are registered on the office's one-page form
 * and follow every step as any request; only the fee is not charged (owner's
 * decision 2026-12-03). The pages of their own (institution vehicles,
 * institution permits) are gone, and with them the permissions those pages
 * were opened with. Permits and vehicles already on record are untouched.
 */
return new class extends Migration
{
    /** @var list<string> */
    private const array PERMISSIONS = [
        'institution-permits.issue',
        'institution-permits.view',
        'institution-permits.revoke',
        'institution-vehicles.view',
        'institution-vehicles.create',
        'institution-vehicles.update',
        'institution-vehicles.delete',
    ];

    public function up(): void
    {
        // Rows in role_has_permissions and model_has_permissions go with them (cascade).
        DB::table('permissions')->whereIn('name', self::PERMISSIONS)->where('guard_name', 'web')->delete();
        app('cache')->forget(config('permission.cache.key'));
    }

    public function down(): void
    {
        // The pages are not coming back with a rollback of the schema: nothing to restore.
    }
};
