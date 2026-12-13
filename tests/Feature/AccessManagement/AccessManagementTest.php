<?php

namespace Tests\Feature\AccessManagement;

use App\Modules\AccessManagement\Database\Seeders\AccessManagementSeeder;
use App\Modules\AccessManagement\Filament\Pages\Dashboard;
use App\Modules\AccessManagement\Filament\Resources\Permissions\PermissionResource;
use App\Modules\AccessManagement\Filament\Resources\Roles\Pages\CreateRole;
use App\Modules\AccessManagement\Filament\Widgets\AccessStats;
use App\Modules\AccessManagement\Filament\Widgets\LocationsOverview;
use App\Modules\AccessManagement\Filament\Widgets\RecentSecurityEvents;
use App\Modules\AccessManagement\Models\AuthEvent;
use App\Modules\AccessManagement\Models\Location;
use App\Modules\AccessManagement\Models\Module;
use App\Modules\AccessManagement\Models\Permission;
use App\Modules\AccessManagement\Models\Role;
use App\Modules\AccessManagement\Models\User;
use App\Modules\AccessManagement\Policies\RolePolicy;
use App\Modules\AccessManagement\Services\AuditLogger;
use App\Modules\AccessManagement\Services\LocationContext;
use App\Modules\AccessManagement\Services\ModuleRegistry;
use App\Modules\AccessManagement\Services\RoleAccessManager;
use App\Modules\AccessManagement\Services\RoleTemplateCatalog;
use App\Modules\AccessManagement\Services\SessionManager;
use App\Modules\POS\Filament\Pages\PosTerminal;
use App\Modules\POS\Services\PosPermissions;
use App\Modules\Reporting\Filament\Pages\InventoryReports;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

class AccessManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_cashier_template_defaults_to_branch_scoped_pos_permissions_only(): void
    {
        $template = RoleTemplateCatalog::definitions()['cashier'];

        $this->assertSame(['branch'], $template['location_types']);
        $this->assertEqualsCanonicalizing([
            PosPermissions::VIEW,
            PosPermissions::CHECKOUT,
            PosPermissions::RETURNS,
            PosPermissions::SHIFTS_OPEN,
            PosPermissions::SHIFTS_CLOSE,
        ], $template['permissions']);
        $this->assertNotContains(PosPermissions::RETURNS, $template['optional']);
    }

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('access-management.seed_admin', [
            'name' => 'Super Admin',
            'email' => 'admin@example.test',
            'password' => 'a-secure-test-password',
        ]);
    }

    public function test_registration_and_explicit_provisioning_are_idempotent(): void
    {
        $location = Location::create(['name' => 'Main Branch', 'code' => 'MAIN', 'type' => 'branch', 'is_active' => true]);
        $this->seed(AccessManagementSeeder::class);
        $this->provisionTestSuperAdmin();
        $this->seed(AccessManagementSeeder::class);
        $this->provisionTestSuperAdmin();

        $user = User::where('email', 'admin@example.test')->firstOrFail();
        $this->assertTrue($user->is_active);
        $this->assertTrue($user->must_change_password);
        $this->assertTrue($user->isGlobalSuperAdmin());
        $this->assertSame(1, User::where('email', $user->email)->count());
        $this->assertSame(count(app(ModuleRegistry::class)->implementedPermissions()), Permission::count());
        $this->assertSame(1, Role::whereNull('location_id')->where('name', 'super_admin')->count());
        $this->assertSame(['cashier', 'stock_manager'], Role::where('location_id', $location->id)->orderBy('name')->pluck('name')->all());
    }

    public function test_seeder_preserves_existing_users_without_provisioning(): void
    {
        $user = User::factory()->create(['email' => 'admin@example.test', 'is_active' => false]);
        $before = $user->refresh()->getAttributes();
        $this->seed(AccessManagementSeeder::class);
        $this->assertSame($before, $user->refresh()->getAttributes());
        $this->assertFalse($user->isGlobalSuperAdmin());
    }

    public function test_panel_access_requires_active_and_explicitly_authorized_user(): void
    {
        $panel = Filament::getPanel('admin');
        $inactive = User::factory()->create(['is_active' => false]);
        $unauthorized = User::factory()->create(['is_active' => true]);
        $this->assertFalse($inactive->canAccessPanel($panel));
        $this->assertFalse($unauthorized->canAccessPanel($panel));
    }

    public function test_permission_view_routes_use_the_non_nullable_primary_key(): void
    {
        $permission = new Permission;
        $permission->forceFill(['id' => 42, 'slug' => null, 'uuid' => null]);

        $this->assertSame('id', $permission->getRouteKeyName());
        $this->assertSame(42, $permission->getRouteKey());
        $this->assertSame('permissions.id', PermissionResource::getRecordRouteKeyName());
        $this->assertStringContainsString(
            '/admin/permissions/42',
            PermissionResource::getUrl('view', ['record' => $permission], panel: 'admin'),
        );
    }

    public function test_pos_only_user_can_access_the_panel_without_administrative_permissions(): void
    {
        $this->seed(AccessManagementSeeder::class);
        $location = Location::create(['name' => 'POS Branch', 'code' => 'POS-BR', 'type' => 'branch', 'is_active' => true]);
        $user = $this->userAtLocationWithPermissions($location, 'pos_only', [
            'pos.view', 'pos.checkout', 'pos.shifts.open', 'pos.shifts.close',
        ]);
        Module::query()->where('code', 'pos')->update(['is_active' => true]);

        $this->assertTrue($user->canAccessPanel(Filament::getPanel('admin')));
        $this->assertFalse($user->fresh()->can('users.view'));
        $this->actingAs($user);
        $this->assertTrue(PosTerminal::canAccess());
        Module::query()->where('code', 'pos')->update(['is_active' => false]);
        $this->assertFalse($user->fresh()->canAccessPanel(Filament::getPanel('admin')));
    }

    public function test_reporting_only_user_can_access_an_authorized_report_page(): void
    {
        $this->seed(AccessManagementSeeder::class);
        $location = Location::create(['name' => 'Reports Branch', 'code' => 'RPT-BR', 'type' => 'branch', 'is_active' => true]);
        $user = $this->userAtLocationWithPermissions($location, 'reports_only', [
            'reporting.inventory.view',
            'inventory.stock_balances.view',
            'inventory.stock_movements.view',
        ]);
        Module::query()->whereIn('code', ['reporting', 'inventory'])->update(['is_active' => true]);

        $this->assertTrue($user->canAccessPanel(Filament::getPanel('admin')));
        $this->assertFalse($user->fresh()->can('users.view'));
        $this->actingAs($user);
        $this->assertTrue(InventoryReports::canAccess());
    }

    public function test_panel_access_evaluates_permissions_in_each_assigned_location(): void
    {
        $this->seed(AccessManagementSeeder::class);
        $first = Location::create(['name' => 'First Branch', 'code' => 'FIRST-BR', 'type' => 'branch', 'is_active' => true]);
        $second = Location::create(['name' => 'Second Branch', 'code' => 'SECOND-BR', 'type' => 'branch', 'is_active' => true]);
        $user = $this->userAtLocationWithPermissions($first, 'first_branch_pos', ['pos.view']);
        $user->locations()->attach($second);
        Module::query()->where('code', 'pos')->update(['is_active' => true]);

        app(LocationContext::class)->setFor($user, $second->id);
        $this->assertFalse($user->fresh()->can('pos.view'));
        $this->assertTrue($user->canAccessPanel(Filament::getPanel('admin')));
        $this->assertSame((int) $first->id, (int) getPermissionsTeamId());
    }

    public function test_operational_dashboard_hides_ungranted_administrative_widgets(): void
    {
        $this->seed(AccessManagementSeeder::class);
        $location = Location::create(['name' => 'Dashboard Branch', 'code' => 'DASH-BR', 'type' => 'branch', 'is_active' => true]);
        $user = $this->userAtLocationWithPermissions($location, 'dashboard_pos', ['pos.view']);
        Module::query()->where('code', 'pos')->update(['is_active' => true]);
        app(LocationContext::class)->setFor($user, $location->id);
        $this->actingAs($user);

        $this->assertTrue(Dashboard::canAccess());
        $this->assertFalse(AccessStats::canView());
        $this->assertFalse(LocationsOverview::canView());
        $this->assertFalse(RecentSecurityEvents::canView());
        $this->assertCount(0, app(LocationsOverview::class)->locations());
        $this->assertCount(0, app(RecentSecurityEvents::class)->events());
    }

    public function test_role_template_defaults_respect_delegation_and_location_type(): void
    {
        $this->seed(AccessManagementSeeder::class);
        $branch = Location::create(['name' => 'Template Branch', 'code' => 'TMPL-BR', 'type' => 'branch', 'is_active' => true]);
        $warehouse = Location::create(['name' => 'Template Warehouse', 'code' => 'TMPL-WH', 'type' => 'warehouse', 'is_active' => true]);
        $actor = $this->userAtLocationWithPermissions($branch, 'template_author', [
            'roles.create',
            'permissions.assign',
            'pos.view',
            'pos.checkout',
            'pos.shifts.open',
            'pos.shifts.close',
        ]);
        $catalog = app(RoleTemplateCatalog::class);

        $this->assertArrayHasKey('cashier', $catalog->optionsFor($actor, $branch->id));
        $this->assertArrayNotHasKey('cashier', $catalog->optionsFor($actor, $warehouse->id));
        $this->assertEqualsCanonicalizing(
            Permission::query()->whereIn('name', ['pos.view', 'pos.checkout', 'pos.shifts.open', 'pos.shifts.close'])
                ->pluck('id')->map(fn ($id): int => (int) $id)->all(),
            $catalog->permissionIdsFor($actor, 'cashier', $branch->id),
        );
        $this->expectException(ValidationException::class);
        $catalog->permissionIdsFor($actor, 'accountant', $branch->id);
    }

    public function test_selecting_a_role_template_populates_the_permission_matrix(): void
    {
        $this->seed(AccessManagementSeeder::class);
        $this->provisionTestSuperAdmin();
        $admin = User::where('email', 'admin@example.test')->firstOrFail();
        $admin->forceFill(['must_change_password' => false])->save();
        $location = Location::create(['name' => 'Template UI Branch', 'code' => 'TMPL-UI', 'type' => 'branch', 'is_active' => true]);
        $expectedPermissionIds = app(RoleTemplateCatalog::class)->permissionIdsFor($admin, 'cashier', $location->id);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $component = Livewire::actingAs($admin)->test(CreateRole::class)
            ->fillForm(['name' => 'template_ui_test', 'scope' => 'location', 'location_id' => $location->id])
            ->set('data.permission_template', 'cashier');

        $this->assertEqualsCanonicalizing($expectedPermissionIds, $component->get('data.permission_ids'));
    }

    public function test_role_template_save_keeps_existing_permission_delegation_enforced(): void
    {
        $this->seed(AccessManagementSeeder::class);
        $location = Location::create(['name' => 'Delegation Branch', 'code' => 'DELEG-BR', 'type' => 'branch', 'is_active' => true]);
        $actor = $this->userAtLocationWithPermissions($location, 'template_delegator', [
            'roles.create',
            'permissions.assign',
            'pos.view',
            'pos.checkout',
            'pos.shifts.open',
            'pos.shifts.close',
        ]);
        $catalog = app(RoleTemplateCatalog::class);
        $permissionIds = $catalog->permissionIdsFor($actor, 'cashier', $location->id);

        $role = app(RoleAccessManager::class)->save($actor, [
            'name' => 'scoped_cashier_template',
            'scope' => 'location',
            'location_id' => $location->id,
            'permission_template' => 'cashier',
            'permission_ids' => $permissionIds,
        ]);
        $this->assertEqualsCanonicalizing(
            ['pos.view', 'pos.checkout', 'pos.shifts.open', 'pos.shifts.close'],
            $role->permissions()->pluck('name')->all(),
        );

        $this->expectException(AuthorizationException::class);
        app(RoleAccessManager::class)->save($actor, [
            'name' => 'unowned_accountant_template',
            'scope' => 'location',
            'location_id' => $location->id,
            'permission_template' => 'accountant',
            'permission_ids' => Permission::query()->whereIn('name', [
                'payments.view', 'sales.invoices.view', 'purchasing.vendor_bills.view',
                'purchasing.vendor_payments.view', 'treasury.accounts.view', 'reporting.treasury.view',
            ])->pluck('id')->all(),
        ]);
    }

    public function test_global_super_admin_can_access_panel_and_system_role_is_protected(): void
    {
        $this->seed(AccessManagementSeeder::class);
        $this->provisionTestSuperAdmin();
        $user = User::where('email', 'admin@example.test')->firstOrFail();
        $role = Role::where('name', 'super_admin')->whereNull('location_id')->firstOrFail();
        $this->assertTrue($user->canAccessPanel(Filament::getPanel('admin')));
        $this->assertFalse(app(RolePolicy::class)->update($user, $role));
        $this->assertFalse(app(RolePolicy::class)->delete($user, $role));
        $user->forceFill(['must_change_password' => false])->save();
        $this->actingAs($user)->get('/admin/roles')->assertOk();
    }

    public function test_location_roles_are_isolated_when_context_switches_and_cache_is_refreshed(): void
    {
        $permission = Permission::create(['name' => 'roles.view', 'guard_name' => 'web']);
        [$first, $second] = collect(['First', 'Second'])->map(fn ($name) => Location::create([
            'name' => $name, 'code' => strtoupper($name), 'type' => 'branch', 'is_active' => true,
        ]))->all();
        $user = User::factory()->create(['is_active' => true]);
        $user->locations()->attach([$first->id, $second->id]);

        app(LocationContext::class)->setFor($user, $first->id);
        $role = Role::create(['name' => 'manager', 'guard_name' => 'web', 'location_id' => $first->id]);
        $role->givePermissionTo($permission);
        $user->assignRole($role);
        $this->assertTrue($user->fresh()->can('roles.view'));

        app(LocationContext::class)->setFor($user, $second->id);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->assertFalse($user->fresh()->can('roles.view'));
    }

    public function test_ordinary_manager_cannot_cross_locations_or_delegate_unowned_permissions(): void
    {
        $first = Location::create(['name' => 'First', 'code' => 'FIRST', 'type' => 'branch', 'is_active' => true]);
        $second = Location::create(['name' => 'Second', 'code' => 'SECOND', 'type' => 'branch', 'is_active' => true]);
        $user = User::factory()->create();
        $user->locations()->attach($first);
        app(LocationContext::class)->setFor($user, $first->id);
        foreach (['roles.view', 'roles.update'] as $name) {
            Permission::create(['name' => $name, 'guard_name' => 'web']);
        }
        $ownRole = Role::create(['name' => 'own-manager', 'guard_name' => 'web', 'location_id' => $first->id]);
        $ownRole->syncPermissions(['roles.view', 'roles.update']);
        $user->assignRole($ownRole);
        $foreignRole = Role::create(['name' => 'foreign', 'guard_name' => 'web', 'location_id' => $second->id]);

        $policy = app(RolePolicy::class);
        $this->assertTrue($policy->update($user->fresh(), $ownRole));
        $this->assertFalse($policy->update($user, $foreignRole));
        $this->assertFalse($policy->assignPermissions($user, $ownRole));
    }

    public function test_unauthorized_location_switch_is_rejected(): void
    {
        $location = Location::create(['name' => 'Other', 'code' => 'OTHER', 'type' => 'warehouse', 'is_active' => true]);
        $user = User::factory()->create();
        $this->expectException(AuthorizationException::class);
        app(LocationContext::class)->setFor($user, $location->id);
    }

    public function test_auth_provider_and_password_reset_use_module_user(): void
    {
        Notification::fake();
        $user = User::factory()->create();

        $this->assertSame(User::class, config('auth.providers.users.model'));
        $this->assertSame(Password::RESET_LINK_SENT, Password::sendResetLink(['email' => $user->email]));
        Notification::assertSentTo($user, ResetPassword::class);
    }

    public function test_forced_password_change_blocks_admin_pages_but_allows_change_form(): void
    {
        $this->seed(AccessManagementSeeder::class);
        $this->provisionTestSuperAdmin();
        $user = User::where('email', 'admin@example.test')->firstOrFail();

        $user->forceFill(['must_change_password' => true])->save();

        $this->actingAs($user)->get('/admin/roles')->assertRedirect(route('access-management.password.edit'));
        $this->actingAs($user)->get(route('access-management.password.edit'))->assertOk();
    }

    public function test_session_manager_deletes_real_database_session(): void
    {
        $user = User::factory()->create();
        DB::table('sessions')->insert([
            ['id' => 'kept-session', 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()],
            ['id' => 'remote-session', 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()],
        ]);

        $this->assertSame(1, app(SessionManager::class)->revokeAll($user, 'kept-session'));
        $this->assertDatabaseHas('sessions', ['id' => 'kept-session']);
        $this->assertDatabaseMissing('sessions', ['id' => 'remote-session']);
    }

    public function test_session_manager_can_revoke_orphaned_session_without_touching_owned_sessions(): void
    {
        $user = User::factory()->create();
        DB::table('sessions')->insert([
            ['id' => 'orphan-session', 'user_id' => null, 'payload' => '', 'last_activity' => time()],
            ['id' => 'owned-session', 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()],
        ]);

        $this->assertTrue(app(SessionManager::class)->revoke('orphan-session', null));
        $this->assertDatabaseMissing('sessions', ['id' => 'orphan-session']);
        $this->assertDatabaseHas('sessions', ['id' => 'owned-session', 'user_id' => $user->id]);
        $this->assertDatabaseHas('auth_events', [
            'event' => 'session_revoked',
            'actor_user_id' => null,
            'target_user_id' => null,
        ]);
    }

    public function test_audit_logger_strips_secrets_and_events_are_append_only(): void
    {
        $user = User::factory()->create();
        $event = app(AuditLogger::class)->record('security_test', $user, [
            'safe' => 'value', 'password' => 'secret', 'nested' => ['token' => 'secret'],
        ]);

        $this->assertSame(['safe' => 'value', 'nested' => []], $event->metadata);
        $event->event = 'tampered';
        $this->assertFalse($event->save());
        $this->assertSame('security_test', AuthEvent::findOrFail($event->id)->event);
    }

    public function test_super_admin_can_render_all_access_management_resources(): void
    {
        $this->seed(AccessManagementSeeder::class);
        $this->provisionTestSuperAdmin();
        $user = User::where('email', 'admin@example.test')->firstOrFail();
        $user->forceFill(['must_change_password' => false])->save();

        foreach (['/admin', '/admin/profile', '/admin/users', '/admin/users/create', '/admin/locations', '/admin/locations/create', '/admin/roles', '/admin/roles/create', '/admin/security-events/auth-events', '/admin/sessions/database-sessions'] as $url) {
            $this->actingAs($user)->get($url)->assertOk();
        }
    }

    public function test_auth_event_detail_resolves_location_metadata_to_location_name(): void
    {
        $this->seed(AccessManagementSeeder::class);
        $this->provisionTestSuperAdmin();
        $user = User::where('email', 'admin@example.test')->firstOrFail();
        $user->forceFill(['must_change_password' => false])->save();
        $location = Location::create([
            'name' => 'Detail Branch',
            'code' => 'DETAIL',
            'type' => 'branch',
            'is_active' => true,
        ]);
        $event = AuthEvent::query()->create([
            'actor_user_id' => $user->id,
            'target_user_id' => $user->id,
            'event' => 'location_created',
            'location_id' => $location->id,
            'metadata' => ['location_id' => $location->id],
            'occurred_at' => now(),
        ]);

        $this->actingAs($user)
            ->get('/admin/security-events/auth-events/'.$event->getRouteKey())
            ->assertOk()
            ->assertSee('Detail Branch')
            ->assertDontSee('location_id</th>', false);
    }

    public function test_role_permission_matrix_state_creates_a_scoped_role(): void
    {
        $this->seed(AccessManagementSeeder::class);
        $this->provisionTestSuperAdmin();
        $user = User::where('email', 'admin@example.test')->firstOrFail();
        $user->forceFill(['must_change_password' => false])->save();
        $location = Location::create(['name' => 'Matrix Branch', 'code' => 'MATRIX', 'type' => 'branch', 'is_active' => true]);
        $permissionIds = Permission::query()->whereIn('name', ['users.view', 'roles.view'])->pluck('id')->all();
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::actingAs($user)->test(CreateRole::class)
            ->fillForm(['name' => 'matrix_manager', 'scope' => 'location', 'location_id' => $location->id, 'permission_ids' => $permissionIds])
            ->call('create')
            ->assertHasNoFormErrors();

        $role = Role::where('name', 'matrix_manager')->where('location_id', $location->id)->firstOrFail();
        $this->assertEqualsCanonicalizing($permissionIds, $role->permissions()->pluck('permissions.id')->all());
    }

    /**
     * @param  list<string>  $permissionNames
     */
    private function userAtLocationWithPermissions(Location $location, string $roleName, array $permissionNames): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->locations()->attach($location);
        app(LocationContext::class)->setFor($user, (int) $location->id);

        $role = Role::create([
            'name' => $roleName,
            'guard_name' => 'web',
            'location_id' => $location->id,
        ]);
        $role->syncPermissions($permissionNames);
        $user->assignRole($role);

        return $user;
    }
}
