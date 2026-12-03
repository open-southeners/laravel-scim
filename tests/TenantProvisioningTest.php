<?php

namespace OpenSoutheners\LaravelScim\Tests;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use OpenSoutheners\LaravelScim\Attributes\ScimSchemaAttribute;
use OpenSoutheners\LaravelScim\Repository;
use OpenSoutheners\LaravelScim\Schemas\UserScimSchema;
use OpenSoutheners\LaravelScim\Support\SCIM;

class TenantProvisioningTest extends TestCase
{
    private const PATCH_SCHEMA = 'urn:ietf:params:scim:api:messages:2.0:PatchOp';

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('scim_accounts', function (Blueprint $table) {
            $table->string('account_key')->primary();
            $table->unsignedBigInteger('tenant_id');
            $table->string('email');
            $table->string('display_name')->nullable();
            $table->string('external_id')->nullable();
            $table->boolean('enabled')->default(true);
            $table->text('stored_roles')->nullable();
        });

        app(Repository::class)->add(ScimAccount::class, TenantUserSchema::class, SCIM::schemaUri('User'));
    }

    public function testSingleResourceRoutesRespectTheAuthenticatedTenantAndStringKeys(): void
    {
        $inTenant = $this->account('0');
        $otherTenant = $this->account('other-tenant', tenant: auth()->id() + 1);
        $seen = [];

        Gate::after(function ($user, $ability, $result, array $arguments) use (&$seen) {
            if ($ability === 'scim.scim_accounts.view') {
                $seen = $arguments;
            }
        });

        $this->getJson('/scim/v2/Users/'.$inTenant->getKey())->assertOk()->assertJsonPath('id', '0');
        $this->assertInstanceOf(ScimAccount::class, $seen[0]);
        $this->assertTrue($inTenant->is($seen[0]));

        $url = '/scim/v2/Users/'.$otherTenant->getKey();
        $this->getJson($url)->assertNotFound()->assertJsonPath('status', '404');
        $this->putJson($url, ['userName' => 'changed@example.com'])->assertNotFound();
        $this->patchAccount($otherTenant, ['op' => 'replace', 'path' => 'active', 'value' => false])->assertNotFound();
        $this->deleteJson($url)->assertNotFound();

        $this->assertDatabaseHas('scim_accounts', [
            'account_key' => $otherTenant->getKey(),
            'email' => 'other-tenant@example.com',
            'enabled' => true,
        ]);
    }

    public function testCustomRouteBindingResolvesAnAliasWithinTheTenantScope(): void
    {
        $inTenant = $this->account('local');
        $otherTenant = $this->account('remote', tenant: auth()->id() + 1);
        app(Repository::class)->add(ScimAccountWithAlias::class, TenantUserSchema::class, SCIM::schemaUri('User'));

        $this->getJson('/scim/v2/Users/'.$inTenant->external_id)->assertOk()->assertJsonPath('id', 'local');
        $this->getJson('/scim/v2/Users/'.$otherTenant->external_id)->assertNotFound();
        $this->deleteJson('/scim/v2/Users/'.$otherTenant->external_id)->assertNotFound();

        $this->assertDatabaseHas('scim_accounts', ['account_key' => 'remote']);
    }

    public function testCaseInsensitiveListFiltersCannotBroadenTheTenantScope(): void
    {
        $this->account('local');
        $this->account('remote', tenant: auth()->id() + 1);

        $filter = 'USERNAME eq "local@example.com" OR UserName eq "remote@example.com"';
        $this->getJson('/scim/v2/Users?'.http_build_query(['filter' => $filter]))
            ->assertOk()
            ->assertJsonCount(1, 'Resources')
            ->assertJsonPath('Resources.0.id', 'local');
    }

    public function testPatchOnlyWritesTouchedAttributesAndIgnoresArraysMappedToScalarColumns(): void
    {
        $account = $this->account('local');
        Event::listen('scim.model.updating: '.ScimAccount::class, function (ScimAccount $account) {
            $account->display_name = 'Changed by listener';
        });

        $this->patchAccount($account, [
            'op' => 'replace',
            'value' => [
                'EMAILS' => [['value' => 'ignored@example.com']],
                'Roles' => [['value' => 'operator', 'display' => 'Operator']],
            ],
        ])->assertOk()->assertJsonPath('roles.0.value', 'operator')->assertJsonPath('roles.0.primary', false);

        $account->refresh();
        $this->assertSame('local@example.com', $account->email);
        $this->assertSame('Changed by listener', $account->display_name);
        $this->assertSame([['value' => 'operator', 'type' => null, 'primary' => false]], $account->stored_roles);
    }

    public function testPatchSkipsAttributesWithoutABackingColumn(): void
    {
        $account = $this->account('local');
        app(Repository::class)->add(ScimAccount::class, UnmappedTenantUserSchema::class, SCIM::schemaUri('User'));

        $this->patchAccount($account, [
            'op' => 'replace',
            'value' => [
                'active' => 'False',
                'roles' => [['value' => 'operator', 'display' => 'Operator']],
            ],
        ])->assertOk();

        $this->assertTrue($account->refresh()->enabled);
        $this->assertNull($account->stored_roles);
    }

    public function testEntraCanReplaceAPathlessAttributeMapAndUseStringBooleans(): void
    {
        $account = $this->account('local');

        $this->patchAccount($account, [
            'op' => 'Replace',
            'value' => ['ACTIVE' => 'False', 'DisplayName' => 'Renamed'],
        ])->assertOk()->assertJsonPath('active', false)->assertJsonPath('displayName', 'Renamed');

        $this->assertFalse($account->refresh()->enabled);
        $this->assertSame('Renamed', $account->display_name);

        $this->putJson('/scim/v2/Users/'.$account->getKey(), [
            'userName' => $account->email,
            'active' => 'True',
        ])->assertOk()->assertJsonPath('active', true)->assertJsonPath('displayName', 'Renamed');

        $this->putJson('/scim/v2/Users/'.$account->getKey(), [
            'userName' => $account->email,
            'displayName' => null,
        ])->assertOk()->assertJsonPath('active', true)->assertJsonPath('displayName', null);
    }

    public function testCreateKeepsModelDefaultsAndCoercesSuppliedBooleanValues(): void
    {
        Event::listen('scim.model.creating: '.ScimAccount::class, function (ScimAccount $account) {
            $account->account_key = 'new-account';
            $account->tenant_id = auth()->id();
        });

        $this->postJson('/scim/v2/Users', [
            'userName' => 'new@example.com',
            'active' => 'False',
            'emails' => [['value' => 'ignored@example.com']],
        ])->assertCreated()->assertJsonPath('active', false);

        $this->assertDatabaseHas('scim_accounts', [
            'account_key' => 'new-account',
            'email' => 'new@example.com',
            'enabled' => false,
        ]);
    }

    public function testCaseInsensitivePatchPathsMatchBooleanFilters(): void
    {
        $account = $this->account('local');
        $account->update(['stored_roles' => [
            ['value' => 'operator', 'primary' => true],
            ['value' => 'viewer', 'primary' => false],
        ]]);

        $this->patchAccount($account, [
            'op' => 'replace',
            'path' => 'RoLeS[PrImArY EQ "True"].VaLuE',
            'value' => 'admin',
        ])->assertOk()
            ->assertJsonPath('roles.0.value', 'admin')
            ->assertJsonPath('roles.1.value', 'viewer');
    }

    public function testUnsupportedPatchFilterReturnsAScimErrorAndLeavesDataUntouched(): void
    {
        $account = $this->account('local');
        $account->update(['stored_roles' => [['value' => 'viewer']]]);

        $this->patchAccount($account, [
            'op' => 'replace',
            'path' => 'roles[value co "view"].value',
            'value' => 'admin',
        ])->assertStatus(400)->assertJsonPath('scimType', 'invalidFilter');

        $this->assertSame('viewer', $account->refresh()->stored_roles[0]['value']);
    }

    public function testReplacingAnUnmatchedFilteredValueReturnsNoTarget(): void
    {
        $account = $this->account('local');
        $account->update(['stored_roles' => [['value' => 'viewer']]]);

        $this->patchAccount($account, [
            'op' => 'replace',
            'path' => 'roles[value eq "missing"].value',
            'value' => 'admin',
        ])->assertStatus(400)->assertJsonPath('scimType', 'noTarget');

        $this->assertSame([['value' => 'viewer']], $account->refresh()->stored_roles);
    }

    public function testBooleanListFiltersRejectOrderingOperators(): void
    {
        $this->account('local');

        $this->getJson('/scim/v2/Users?'.http_build_query(['filter' => 'active gt true']))
            ->assertStatus(400)->assertJsonPath('scimType', 'invalidFilter');

        $this->getJson('/scim/v2/Users?'.http_build_query(['filter' => 'active eq TRUE']))
            ->assertOk()->assertJsonCount(1, 'Resources');
    }

    public function testDeletingListenerCanKeepTheSharedModel(): void
    {
        $account = $this->account('local');
        $deleting = false;
        $deleted = false;

        Event::listen('scim.model.deleting: '.ScimAccount::class, function (ScimAccount $model) use ($account, &$deleting) {
            $deleting = $model->is($account);

            return false;
        });
        Event::listen('scim.model.deleted: '.ScimAccount::class, function () use (&$deleted) {
            $deleted = true;
        });

        $this->deleteJson('/scim/v2/Users/'.$account->getKey())->assertNoContent();

        $this->assertTrue($deleting);
        $this->assertFalse($deleted);
        $this->assertDatabaseHas('scim_accounts', ['account_key' => $account->getKey()]);
    }

    public function testUnexpectedExceptionReturnsOnlyTheScimErrorEnvelope(): void
    {
        $account = $this->account('local');
        config(['app.debug' => true]);
        Event::listen('scim.model.updating: '.ScimAccount::class, function () {
            throw new \RuntimeException('private connection details');
        });

        $this->patchAccount($account, ['op' => 'replace', 'path' => 'active', 'value' => false])
            ->assertInternalServerError()
            ->assertHeader('Content-Type', 'application/scim+json')
            ->assertExactJson([
                'schemas' => ['urn:ietf:params:scim:api:messages:2.0:Error'],
                'status' => '500',
            ]);
    }

    private function account(string $key, ?int $tenant = null): ScimAccount
    {
        return ScimAccount::query()->create([
            'account_key' => $key,
            'tenant_id' => $tenant ?? auth()->id(),
            'email' => $key.'@example.com',
            'display_name' => 'Original',
            'external_id' => 'alias-'.$key,
        ]);
    }

    private function patchAccount(ScimAccount $account, array $operation)
    {
        return $this->patchJson('/scim/v2/Users/'.$account->getKey(), [
            'schemas' => [self::PATCH_SCHEMA],
            'Operations' => [$operation],
        ], ['CONTENT_TYPE' => 'application/scim+json']);
    }
}

class ScimAccount extends Model
{
    public $timestamps = false;

    public $incrementing = false;

    protected $table = 'scim_accounts';

    protected $primaryKey = 'account_key';

    protected $keyType = 'string';

    protected $guarded = [];

    protected $casts = ['enabled' => 'boolean', 'stored_roles' => 'array'];
}

class ScimAccountWithAlias extends ScimAccount
{
    public function resolveScimRouteBinding(string $value): ?static
    {
        return static::query()->where('external_id', $value)->first();
    }
}

readonly class TenantUserSchema extends UserScimSchema
{
    public function __construct(
        #[ScimSchemaAttribute(modelAttribute: 'email')]
        string $userName,
        #[ScimSchemaAttribute(modelAttribute: 'display_name')]
        public ?string $displayName = null,
        #[ScimSchemaAttribute(modelAttribute: 'enabled')]
        ?bool $active = null,
        #[ScimSchemaAttribute(modelAttribute: 'email', multiValued: true)]
        ?array $emails = null,
        #[ScimSchemaAttribute(modelAttribute: 'stored_roles', multiValued: true)]
        ?array $roles = null,
    ) {
        $this->userName = $userName;
        $this->active = $active;
        $this->emails = $emails;
        $this->roles = $roles;
    }

    public static function query(Builder $query): void
    {
        $query->where('tenant_id', auth()->id())->orWhere('tenant_id', auth()->id() + 10);
    }
}

readonly class UnmappedTenantUserSchema extends UserScimSchema
{
    public function __construct(
        #[ScimSchemaAttribute(modelAttribute: 'email')]
        string $userName,
        #[ScimSchemaAttribute]
        ?bool $active = null,
        #[ScimSchemaAttribute(multiValued: true)]
        ?array $roles = null,
    ) {
        $this->userName = $userName;
        $this->active = $active;
        $this->roles = $roles;
    }

    public static function query(Builder $query): void
    {
        $query->where('tenant_id', auth()->id());
    }
}
