<?php

namespace App\Tests\e2e\Entity;

use App\Entity\Club;
use App\Tests\e2e\Entity\Abstract\AbstractEntityApiTestCase;
use App\Tests\Enum\ResponseCodeEnum;
use App\Tests\Factory\ClubFactory;
use App\Tests\Factory\MemberPresenceFactory;
use App\Tests\Story\_InitStory;
use App\Tests\Story\ActivityStory;
use App\Tests\Story\GlobalSettingStory;
use App\Tests\Story\SalePaymentModeStory;
use Zenstruck\Foundry\Persistence\Proxy;

class ClubTest extends AbstractEntityApiTestCase {
  #[\Override]
  protected int $TOTAL_SUPER_ADMIN = 5;

  protected function getClassname(): string {
    return Club::class;
  }

  protected function getRootUrl(): string {
    return '/clubs';
  }

  public function testCreate(): void {
    $payload = [
      "name" => 'Club de test',
    ];

    // Only super admin can create
    $this->makeAllLoggedRequests(
      $payload,
      ResponseCodeEnum::forbidden,
      ResponseCodeEnum::forbidden,
      ResponseCodeEnum::forbidden,
      ResponseCodeEnum::forbidden,
      ResponseCodeEnum::created,
      badgerClub2Code: ResponseCodeEnum::forbidden,
      requestFunction: function (string $level, ?int $id) use ($payload) {
        $this->makePostRequest($this->getRootUrl(), $payload);
      }
    );

  }

  public function testPatch(): void {
    $club1 = _InitStory::club_1();
    $iri = $this->getIriFromResource($club1);

    $payload = [
      "name" => 'Update club de test',
    ];

    // Only super admin can update
    $this->makeAllLoggedRequests(
      $payload,
      supervisorClub1Code: ResponseCodeEnum::forbidden,
      adminClub1Code: ResponseCodeEnum::ok,
      adminClub2Code: ResponseCodeEnum::not_found,
      badgerClub2Code: ResponseCodeEnum::not_found,
      requestFunction: function (string $level, ?int $id) use ($iri, $payload) {
        $this->makePatchRequest($iri, $payload);
      }
    );
  }

  public function testDelete(): void {
    // Only super admin can delete
    $this->makeAllLoggedRequests(
      memberClub1Code: ResponseCodeEnum::forbidden,
      supervisorClub1Code: ResponseCodeEnum::forbidden,
      adminClub1Code: ResponseCodeEnum::forbidden,
      adminClub2Code: ResponseCodeEnum::forbidden,
      superAdminCode: ResponseCodeEnum::no_content,
      badgerClub1Code: ResponseCodeEnum::forbidden,
      badgerClub2Code: ResponseCodeEnum::forbidden,
      requestFunction: function (string $level, ?int $id) {
        $club = ClubFactory::createOne([
          'name' => 'Club to delete',
          'salesEnabled' => true,
          'badgerToken' => 'clubbadger',
        ]);
        $iri = $this->getIriFromResource($club);
        $this->makeDeleteRequest($iri);
      }
    );
  }

  public function testCascadeDeletion(): void {
    $this->loggedAsSuperAdmin();

    // Activity entity is part use ClubLinkedEntityInterface with SelfClubLinkedEntityTrait
    // All entity using SelfClubLinkedEntityTrait will have the same result (cascade delete is set in the trait)
    /** @var \Zenstruck\Foundry\Persistence\Proxy[] $activitiesPool */
    $activitiesPool = ActivityStory::getPool("activities_club1");
    $activityIris = [];
    foreach ($activitiesPool as $activityClub) {
      $activityIris[] = $this->getIriFromResource($activityClub);
    }

    $club1 = _InitStory::club_1();
    $clubIri = $this->getIriFromResource($club1);

    // We check user exist before
    $user = _InitStory::USER_member_club_1();
    $userMembership = $user->getMemberships()->get(0);
    $userMemberIri = $this->getIriFromResource($userMembership->getMember());
    $this->makeGetRequest($userMemberIri);
    $this->assertResponseIsSuccessful();
    // Activity exist
    foreach ($activityIris as $activityIri) {
      $this->makeGetRequest($activityIri);
      $this->assertResponseIsSuccessful();
    }

    // We make the deletion
    $this->makeDeleteRequest($clubIri);
    $this->assertResponseIsSuccessful();

    // We verify all are well removed
    $this->makeGetRequest($userMemberIri);
    $this->assertResponseStatusCodeSame(ResponseCodeEnum::not_found->value);
    foreach ($activityIris as $activityIri) {
      $this->makeGetRequest($activityIri);
      $this->assertResponseStatusCodeSame(ResponseCodeEnum::not_found->value);
    }
  }

  public function testBadgerTokenFieldVisibility(): void {
    $club1 = _InitStory::club_1();
    $iri = $this->getIriFromResource($club1);

    $payloadMatch = [
      '@id' => $iri,
      'badgerToken' => $club1->getBadgerToken(),
    ];

    $success = [
      'loggedAsSuperAdmin',
      'loggedAsAdminClub1',
    ];
    foreach ($success as $function) {
      $this->{$function}();
      $this->makeGetRequest($iri);
      $this->assertJsonContains($payloadMatch);
    }

    $denied = [
      'loggedAsSupervisorClub1',
      'loggedAsMemberClub1',
    ];
    foreach ($denied as $function) {
      $this->{$function}();
      $response = $this->makeGetRequest($iri);
      $this->assertJsonNotHasKey('badgerToken', $response);
    }
  }

  public function testClubDisabledReadOnly(): void {
    $club1 = _InitStory::club_1();
    $clubSettingIri = $this->getIriFromResource($club1->getSettings());

    $iris = [];
    foreach (ActivityStory::getRandomRange('activities_club1', 1, 5) as $actvt) {
      $iris[] = $this->getIriFromResource($actvt);
    }
    $payload = [
      'excludedActivitiesFromOpeningDays' => $iris,
    ];

    $this->loggedAsAdminClub1();
    $this->makePatchRequest($clubSettingIri, $payload);
    $this->assertResponseIsSuccessful();

    // We disable the club, the patch should be denied
    $this->loggedAsSuperAdmin();
    $this->makePatchRequest($this->getIriFromResource($club1), ['isActivated' => false]);
    $this->assertResponseIsSuccessful();
    $this->assertJsonContains([
      "isActivated" => false,
    ]);

    $this->loggedAsAdminClub1();
    $this->makeGetRequest($clubSettingIri);
    $this->assertResponseIsSuccessful(); // Read only

    $this->makePatchRequest($clubSettingIri, $payload);
    $this->assertResponseStatusCodeSame(ResponseCodeEnum::locked_423->value);
    $this->assertJsonContains([
      "detail" => "Club not activated.",
    ]);

    // Super admin can still do whatever he wants
    $this->loggedAsSuperAdmin();
    $this->makePatchRequest($clubSettingIri, $payload);
    $this->assertResponseIsSuccessful();
  }

  public function testClubPresencesDisabled(): void {
    $club1 = _InitStory::club_1();
    $presenceFactory = MemberPresenceFactory::new([
      'date'       => new \DateTimeImmutable('tomorrow'),
      'member' => _InitStory::MEMBER_member_club_1(),
    ])->create();

    $presence = $this->getIriFromResource($presenceFactory);

    $payload = [
      'activities' => [],
    ];

    $this->loggedAsAdminClub1();
    $this->makePatchRequest($presence, $payload);
    $this->assertResponseIsSuccessful();

    // We disable the club, the patch should be denied
    $this->loggedAsSuperAdmin();
    $this->makePatchRequest($this->getIriFromResource($club1), ['presencesEnabled' => false]);
    $this->assertResponseIsSuccessful();
    $this->assertJsonContains([
      "presencesEnabled" => false,
    ]);

    $this->loggedAsAdminClub1();
    $this->makeGetRequest($presence);
    $this->assertResponseIsSuccessful(); // Read only

    $this->makePatchRequest($presence, $payload);
    $this->assertResponseStatusCodeSame(ResponseCodeEnum::locked_423->value);
    $this->assertJsonContains([
      "detail" => "Presences plugin not activated.",
    ]);

    // Super admin can still do whatever he wants
    $this->loggedAsSuperAdmin();
    $this->makePatchRequest($presence, $payload);
    $this->assertResponseIsSuccessful();
  }

  public function testClubSalesDisabled(): void {
    $club1 = _InitStory::club_1();
    $paymentMode = $this->getIriFromResource(SalePaymentModeStory::getRandom('default'));

    $payload = [
      'name' => 'test',
    ];

    $this->loggedAsAdminClub1();
    $this->makePatchRequest($paymentMode, $payload);
    $this->assertResponseIsSuccessful();

    // We disable the club, the patch should be denied
    $this->loggedAsSuperAdmin();
    $this->makePatchRequest($this->getIriFromResource($club1), ['salesEnabled' => false]);
    $this->assertResponseIsSuccessful();
    $this->assertJsonContains([
      "salesEnabled" => false,
    ]);

    $this->loggedAsAdminClub1();
    $this->makeGetRequest($paymentMode);
    $this->assertResponseIsSuccessful(); // Read only

    $this->makePatchRequest($paymentMode, $payload);
    $this->assertResponseStatusCodeSame(ResponseCodeEnum::locked_423->value);
    $this->assertJsonContains([
      "detail" => "Sales plugin not activated.",
    ]);

    // Super admin can still do whatever he wants
    $this->loggedAsSuperAdmin();
    $this->makePatchRequest($paymentMode, $payload);
    $this->assertResponseIsSuccessful();
  }

  public function testClubGenerateBadgerToken(): void {
    $club1 = _InitStory::club_1();
    $iri = $this->getIriFromResource($club1);

    $this->loggedAsAdminClub1();
    $response = $this->makeGetRequest($iri);
    $this->assertResponseIsSuccessful();
    $this->assertEquals("club1longbadgertoken", $response->toArray()["badgerToken"]);

    $this->makePatchRequest($this->getIriFromResource($club1) . "/generate-badger");
    $this->assertResponseIsSuccessful();

    $response = $this->makeGetRequest($iri);
    $this->assertResponseIsSuccessful();
    $this->assertNotEquals("club1longbadgertoken", $response->toArray()["badgerToken"]);
  }

  public function testClubAdminCantEditSuperAdminFields(): void {
    $club1 = _InitStory::club_1();
    $iri = $this->getIriFromResource($club1);

    $payload = [
      "name" => 'Update club de test',
      "contactName" => 'Nom de test',
    ];

    $this->loggedAsAdminClub1();
    $response = $this->makePatchRequest($iri, $payload);

    $this->assertNotEquals("Update club de test", $response->toArray()["name"]);
    $this->assertEquals($club1->getName(), $response->toArray()["name"]);
    $this->assertEquals("Nom de test", $response->toArray()["contactName"]);
  }

  public function testClubProgramDeletion(): void {
    GlobalSettingStory::load(); // We load the default settings so we can send email

    $club1 = _InitStory::club_1();
    $iri = $this->getIriFromResource($club1);

    $this->loggedAsAdminClub1();
    $response = $this->makeGetRequest($iri);
    $this->assertResponseIsSuccessful();
    $this->assertJsonNotHasKey("deletionDate", $response);

    $this->makePatchRequest($this->getIriFromResource($club1) . "/delete");
    $this->assertResponseIsSuccessful();

    $response = $this->makeGetRequest($iri);
    $this->assertResponseIsSuccessful();
    $this->assertJsonHasKey("deletionDate", $response);
  }

}
