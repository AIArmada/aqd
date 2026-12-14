<?php

use AIArmada\Authz\Features\Authorization\Api\RoleAdministrationApi;
use AIArmada\CommerceSupport\Data\RecordReference;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

pest()->use(RefreshDatabase::class);

test('promise schema does not use floating point columns', function () {
    $floatingPointColumns = DB::select(
        "select columns.table_name, columns.column_name, columns.data_type as column_type
        from information_schema.columns
        join information_schema.tables
            on tables.table_schema = columns.table_schema
            and tables.table_name = columns.table_name
        where columns.table_schema = current_schema()
            and tables.table_type = 'BASE TABLE'
            and columns.data_type in ('real', 'double precision')",
    );

    expect($floatingPointColumns)->toBeEmpty();
});

test('money is stored as integer minor units and quantities use fixed precision', function () {
    expect(Schema::getColumnType('money_movements', 'amount_minor'))->toBe('int8')
        ->and(Schema::getColumnType('quantity_subjects', 'total'))->toBe('numeric')
        ->and(Schema::hasColumn('quantity_subjects', 'returned'))->toBeFalse()
        ->and(Schema::getColumnType('quantity_returns', 'quantity'))->toBe('numeric');
});

test('the schema contains only the from-scratch promise surface', function () {
    foreach ([
        'obligation_terms',
        'payment_schedules',
        'financial_transactions',
        'documents',
        'integrations',
    ] as $legacyTable) {
        expect(Schema::hasTable($legacyTable))->toBeFalse($legacyTable.' must not exist.');
    }

    foreach ([
        ['financial_profiles', 'type'],
        ['records', 'description'],
        ['records', 'sensitivity'],
        ['profile_members', 'permissions'],
        ['record_parties', 'status'],
        ['obligations', 'tracking_mode'],
        ['obligations', 'current_total_balance'],
        ['obligations', 'currency_balances'],
    ] as [$table, $column]) {
        expect(Schema::hasColumn($table, $column))->toBeFalse($table.'.'.$column.' must not exist.');
    }
});

test('canonical Authz schema delegates pivot integrity to the owning package lifecycle', function () {
    foreach (['model_has_roles', 'model_has_permissions', 'role_has_permissions'] as $table) {
        expect(Schema::getForeignKeys($table))->toBeEmpty();
    }

    $user = User::factory()->create();
    $record = new RecordReference($user->getMorphClass(), (string) $user->getKey());
    $roles = app(RoleAdministrationApi::class);
    $permissionId = $roles->savePermissionDefinition(null, 'integrity.example', 'web');
    $role = $roles->ensureRole('integrity-example', 'web', null, ['integrity.example']);
    $roles->assignRole($record, $role->id);
    $roles->syncUserPermissions($record, [$permissionId], 'web');

    $this->assertDatabaseHas('model_has_roles', ['role_id' => $role->id, 'model_id' => $user->getKey()]);
    $this->assertDatabaseHas('model_has_permissions', ['permission_id' => $permissionId, 'model_id' => $user->getKey()]);
    $this->assertDatabaseHas('role_has_permissions', ['role_id' => $role->id, 'permission_id' => $permissionId]);
    expect($user->fresh()->can('integrity.example'))->toBeTrue();

    expect($roles->deletePermissionDefinition($permissionId))->toBeTrue();
    $this->assertDatabaseMissing('model_has_permissions', ['permission_id' => $permissionId]);
    $this->assertDatabaseMissing('role_has_permissions', ['permission_id' => $permissionId]);
    expect($user->fresh()->can('integrity.example'))->toBeFalse();

    $replacement = $roles->savePermissionDefinition(null, 'integrity.replacement', 'web');
    $roles->ensureRole('integrity-example', 'web', null, ['integrity.replacement']);
    $this->assertDatabaseHas('role_has_permissions', ['role_id' => $role->id, 'permission_id' => $replacement]);

    expect($roles->deleteRoleDefinition($role->id))->toBeTrue();
    $this->assertDatabaseMissing('model_has_roles', ['role_id' => $role->id]);
    $this->assertDatabaseMissing('role_has_permissions', ['role_id' => $role->id]);
    expect($user->fresh()->can('integrity.replacement'))->toBeFalse()
        ->and(fn () => $roles->assignRole($record, $role->id))->toThrow(ModelNotFoundException::class);

    $newRole = $roles->ensureRole('integrity-example', 'web', null, ['integrity.replacement']);
    expect($newRole->id)->not->toBe($role->id)
        ->and($user->fresh()->can('integrity.replacement'))->toBeFalse();
});

test('canonical schema contains the performance indexes', function () {
    $indexes = [
        'records_profile_id_is_archived_created_at_id_index',
        'obligations_record_id_status_due_on_index',
        'reminders_status_effective_date_index',
        'notifications_notifiable_type_notifiable_id_created_at_index',
        'notifications_notifiable_type_notifiable_id_read_at_index',
        'repayment_plans_one_active_per_period_and_user',
    ];
    $installed = DB::table('pg_indexes')->whereRaw('schemaname = current_schema()')->whereIn('indexname', $indexes)->pluck('indexdef', 'indexname');
    expect($installed)->toHaveCount(6)
        ->and($installed->get('reminders_status_effective_date_index'))->toContain('COALESCE(snoozed_until, remind_on)')
        ->and($installed->get('repayment_plans_one_active_per_period_and_user'))->toContain('CREATE UNIQUE INDEX', 'budget_period_id', 'generated_by', 'WHERE', 'active');
});
