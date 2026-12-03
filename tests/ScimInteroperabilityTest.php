<?php

namespace OpenSoutheners\LaravelScim\Tests;

use Workbench\Database\Factories\UserFactory;

class ScimInteroperabilityTest extends TestCase
{
    public function testPaginationUsesTheExactOffsetAndActualPageSize(): void
    {
        $users = UserFactory::new()->count(3)->create();

        $this->getJson('/scim/v2/Users?startIndex=2&count=2')
            ->assertOk()
            ->assertJsonPath('totalResults', 4)
            ->assertJsonPath('startIndex', 2)
            ->assertJsonPath('itemsPerPage', 2)
            ->assertJsonPath('Resources.0.id', (string) $users[0]->getKey())
            ->assertJsonPath('Resources.1.id', (string) $users[1]->getKey());

        $this->getJson('/scim/v2/Users?startIndex=4&count=2')
            ->assertOk()
            ->assertJsonPath('itemsPerPage', 1)
            ->assertJsonPath('Resources.0.id', (string) $users[2]->getKey());

        $this->getJson('/scim/v2/Users?count=0')
            ->assertOk()
            ->assertJsonPath('totalResults', 4)
            ->assertJsonPath('itemsPerPage', 0)
            ->assertJsonPath('Resources', []);
    }

    public function testExplicitPageSizeIsCappedAndBroadUnpagedFiltersReturnTooMany(): void
    {
        config(['scim.filter.maxResults' => 1]);
        UserFactory::new()->count(2)->sequence(
            ['email' => 'sample-one@example.test'],
            ['email' => 'sample-two@example.test'],
        )->create();

        $filter = http_build_query(['filter' => 'userName sw "sample-"']);
        $this->getJson('/scim/v2/Users?'.$filter)->assertStatus(400)->assertJsonPath('scimType', 'tooMany');
        $this->getJson('/scim/v2/Users?'.$filter.'&count=9')
            ->assertOk()
            ->assertJsonPath('totalResults', 2)
            ->assertJsonPath('itemsPerPage', 1);
    }

    public function testResourceTypeDetailsMatchDiscoveryAndUseRelativeEndpoints(): void
    {
        $listed = $this->getJson('/scim/v2/ResourceTypes')->assertOk()->json('Resources');
        $userType = collect($listed)->firstWhere('id', 'User');

        $this->getJson('/scim/v2/ResourceTypes/User')
            ->assertOk()
            ->assertExactJson($userType)
            ->assertJsonPath('endpoint', '/Users');

        $this->getJson('/scim/v2/ResourceTypes/Group')->assertOk()->assertJsonPath('endpoint', '/Groups');
        $this->getJson('/scim/v2/ResourceTypes/Unknown')->assertNotFound()->assertJsonPath('status', '404');
    }

    public function testCreationAdvertisesTheResourceLocationAndIgnoresClientMetadata(): void
    {
        $created = $this->postJson('/scim/v2/Users', [
            'userName' => 'metadata@example.test',
            'name' => 'Metadata User',
            'meta' => ['location' => 'https://example.test/other', 'resourceType' => 'Group'],
        ])->assertCreated()
            ->assertJsonPath('meta.resourceType', 'User')
            ->assertJsonMissingPath('externalId');

        $location = url('/scim/v2/Users/'.$created->json('id'));
        $created->assertHeader('Location', $location)
            ->assertHeader('Content-Location', $location)
            ->assertJsonPath('meta.location', $location);
        $this->assertIsString($created->json('meta.created'));

        $this->getJson($location)->assertOk()->assertHeader('Content-Location', $location)
            ->assertJsonPath('meta.location', $location);
    }

    public function testSearchRequestUsesBodyFiltersAndAttributeProjection(): void
    {
        $user = UserFactory::new()->create(['email' => 'search@example.test', 'name' => 'Find Me']);

        $response = $this->postJson('/scim/v2/Users/.search', [
            'schemas' => ['urn:ietf:params:scim:api:messages:2.0:SearchRequest'],
            'filter' => 'userName eq "SEARCH@EXAMPLE.TEST"',
            'attributes' => ['UserName', 'meta.resourceType'],
            'count' => 1,
        ])->assertOk()->assertJsonPath('totalResults', 1);

        $this->assertEquals([
            'userName' => 'search@example.test',
            'id' => (string) $user->getKey(),
            'meta' => ['resourceType' => 'User'],
            'schemas' => ['urn:ietf:params:scim:schemas:core:2.0:User'],
        ], $response->json('Resources.0'));

        $this->getJson('/scim/v2/Users/'.$user->getKey().'?excludedAttributes=Name,ID')
            ->assertOk()
            ->assertJsonPath('id', (string) $user->getKey())
            ->assertJsonMissingPath('name');
    }

    public function testDuplicateUserReturnsScimConflict(): void
    {
        UserFactory::new()->create(['email' => 'existing@example.test']);

        $this->postJson('/scim/v2/Users', ['userName' => 'existing@example.test'])
            ->assertConflict()->assertJsonPath('scimType', 'uniqueness');
    }

    public function testMalformedGroupMemberReturnsAValidationErrorWithoutCreatingTheGroup(): void
    {
        $this->postJson('/scim/v2/Groups', [
            'displayName' => 'Invalid member',
            'members' => [['display' => 'Member missing an ID']],
        ])->assertStatus(400)->assertJsonPath('scimType', 'invalidValue');

        $this->assertDatabaseMissing('groups', ['name' => 'Invalid member']);
    }

    public function testMismatchedIfMatchLeavesTheUserUnchanged(): void
    {
        $user = UserFactory::new()->create(['name' => 'Original']);
        $path = '/scim/v2/Users/'.$user->getKey();

        $this->putJson($path, ['userName' => $user->email, 'name' => 'Changed'], ['If-Match' => '"stale"'])
            ->assertStatus(412)->assertJsonPath('status', '412');
        $this->deleteJson($path, [], ['If-Match' => '"stale"'])->assertStatus(412);
        $this->assertSame('Original', $user->refresh()->name);
    }
}
