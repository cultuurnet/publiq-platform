<?php

declare(strict_types=1);

namespace Tests\Insightly;

use App\Domain\Contacts\Contact;
use App\Domain\Contacts\ContactType;
use App\Domain\Integrations\Integration;
use App\Domain\Integrations\IntegrationPartnerStatus;
use App\Domain\Integrations\IntegrationStatus;
use App\Domain\Integrations\IntegrationType;
use App\Domain\Organizations\Address;
use App\Domain\Organizations\Organization;
use App\Domain\Subscriptions\Currency;
use App\Domain\Subscriptions\Subscription;
use App\Domain\Subscriptions\SubscriptionCategory;
use App\Insightly\HttpInsightlyClient;
use App\Insightly\Objects\InsightlyContact;
use App\Insightly\Objects\ProjectStage;
use App\Insightly\Objects\ProjectState;
use App\Insightly\Objects\Role;
use App\Insightly\Pipelines;
use App\Insightly\Resources\ResourceType;
use App\Json;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Request;
use Ramsey\Uuid\Uuid;
use Tests\TestCase;

final class HttpInsightlyClientTest extends TestCase
{
    private HttpInsightlyClient $insightlyClient;

    protected function setUp(): void
    {
        $this->createApplication();

        $this->insightlyClient = new HttpInsightlyClient(
            new Client(
                [
                    'base_uri' => config('insightly.host'),
                    'http_errors' => false,
                ]
            ),
            config('insightly.api_key'),
            new Pipelines(config('insightly.pipelines'))
        );
    }

    /**
     * Insightly is eventually consistent: reads and searches right after a write can return stale data.
     */
    private function waitFor(callable $read, callable $isReady, int $timeoutInSeconds = 60): mixed
    {
        $deadline = time() + $timeoutInSeconds;

        do {
            $result = $read();
            if ($isReady($result)) {
                return $result;
            }
            sleep(2);
        } while (time() < $deadline);

        return $result;
    }

    public function test_it_can_create_and_update_a_contact(): void
    {
        $contact = new Contact(
            Uuid::uuid4(),
            Uuid::uuid4(),
            'jane.doe@anonymous.com',
            ContactType::Technical,
            'Jane',
            'Doe'
        );

        $insightlyId = $this->insightlyClient->contacts()->create($contact);
        $this->assertNotEmpty($insightlyId);

        $updatedContact = new Contact(
            Uuid::uuid4(),
            Uuid::uuid4(),
            'jane.doe@anonymous.com',
            ContactType::Technical,
            'Jeanne',
            'Doe'
        );

        $this->insightlyClient->contacts()->update($updatedContact, $insightlyId);

        $this->insightlyClient->contacts()->delete($insightlyId);
    }

    public function test_it_can_find_a_contact_by_email(): void
    {
        $contact = new Contact(
            Uuid::uuid4(),
            Uuid::uuid4(),
            'jane.doe@anonymous.com',
            ContactType::Technical,
            'Jane',
            'Doe'
        );

        $insightlyId = $this->insightlyClient->contacts()->create($contact);
        $this->assertNotEmpty($insightlyId);

        try {
            $contactIds = $this->waitFor(
                fn () => array_map(
                    static fn (InsightlyContact $contact) => $contact->insightlyId,
                    $this->insightlyClient->contacts()->findByEmail('jane.doe@anonymous.com')->toArray()
                ),
                static fn (array $contactIds) => in_array($insightlyId, $contactIds, true)
            );
            $this->assertContains($insightlyId, $contactIds);
        } finally {
            $this->insightlyClient->contacts()->delete($insightlyId);
        }
    }

    public function test_it_can_create_an_opportunity(): void
    {
        $integration = new Integration(
            Uuid::uuid4(),
            IntegrationType::SearchApi,
            'Test Integration',
            'Test Integration description',
            Uuid::uuid4(),
            IntegrationStatus::Draft,
            IntegrationPartnerStatus::THIRD_PARTY,
        );

        $insightlyId = $this->insightlyClient->opportunities()->create($integration);
        $this->assertNotEmpty($insightlyId);

        $this->insightlyClient->opportunities()->delete($insightlyId);
    }

    public function test_it_can_create_a_project(): void
    {
        $integration = new Integration(
            Uuid::uuid4(),
            IntegrationType::SearchApi,
            'Test Integration',
            'Test Integration description',
            Uuid::uuid4(),
            IntegrationStatus::Draft,
            IntegrationPartnerStatus::THIRD_PARTY,
        );

        $insightlyId = $this->insightlyClient->projects()->create($integration);
        $this->assertNotEmpty($insightlyId);

        $this->insightlyClient->projects()->delete($insightlyId);
    }

    public function test_it_keeps_the_links_when_updating_a_project_with_a_coupon(): void
    {
        $integration = new Integration(
            Uuid::uuid4(),
            IntegrationType::SearchApi,
            'Test Integration',
            'Test Integration description',
            Uuid::uuid4(),
            IntegrationStatus::Draft,
            IntegrationPartnerStatus::THIRD_PARTY,
        );

        $contact = new Contact(
            Uuid::uuid4(),
            Uuid::uuid4(),
            'jane.doe@anonymous.com',
            ContactType::Technical,
            'Jane',
            'Doe'
        );

        $organization = new Organization(
            Uuid::uuid4(),
            'Test Organization',
            'facturatie@publiq.be',
            null,
            new Address('Henegouwenkaai 41-43', '1080', 'Brussel', 'België')
        );

        $insightlyOpportunityId = $this->insightlyClient->opportunities()->create($integration);
        $insightlyContactId = $this->insightlyClient->contacts()->create($contact);
        $insightlyOrganizationId = $this->insightlyClient->organizations()->create($organization);
        $insightlyProjectId = $this->insightlyClient->projects()->create($integration);

        // Same order as ActivateProject
        $this->insightlyClient->projects()->updateState($insightlyProjectId, ProjectState::COMPLETED);
        $this->insightlyClient->projects()->updateStage($insightlyProjectId, ProjectStage::LIVE);
        $this->insightlyClient->projects()->updateSubscription(
            $insightlyProjectId,
            new Subscription(
                Uuid::uuid4(),
                'Basic',
                'Basic plan',
                SubscriptionCategory::Basic,
                IntegrationType::SearchApi,
                Currency::EUR,
                125.0,
                100.0
            ),
            null
        );
        $this->insightlyClient->projects()->linkOpportunity($insightlyProjectId, $insightlyOpportunityId);
        $this->insightlyClient->projects()->linkContact($insightlyProjectId, $insightlyContactId, ContactType::Technical);
        $this->insightlyClient->projects()->linkOrganization($insightlyProjectId, $insightlyOrganizationId);
        $this->insightlyClient->projects()->updateWithCoupon($insightlyProjectId, 'test123');

        // Insightly is eventually consistent, reads right after writes can be stale
        sleep(20);
        $projectAsArray = $this->insightlyClient->projects()->get($insightlyProjectId);

        $this->insightlyClient->projects()->delete($insightlyProjectId);
        $this->insightlyClient->organizations()->delete($insightlyOrganizationId);
        $this->insightlyClient->contacts()->delete($insightlyContactId);
        $this->insightlyClient->opportunities()->delete($insightlyOpportunityId);

        $linkedIds = array_map(static fn (array $link) => $link['LINK_OBJECT_ID'], $projectAsArray['LINKS']);
        sort($linkedIds);
        $expectedIds = [$insightlyOpportunityId, $insightlyContactId, $insightlyOrganizationId];
        sort($expectedIds);
        $this->assertEquals($expectedIds, $linkedIds);

        $this->assertEquals('Test Integration', $projectAsArray['PROJECT_NAME']);
        $this->assertEquals(ProjectState::COMPLETED->value, $projectAsArray['STATUS']);
        $this->assertEquals(config('insightly.pipelines.projects.stages.live'), $projectAsArray['STAGE_ID']);

        $customFields = array_column($projectAsArray['CUSTOMFIELDS'], 'FIELD_VALUE', 'FIELD_NAME');
        $this->assertEquals('Publicatie Search API V3', $customFields['Product__c']);
        $this->assertEquals('Basic', $customFields['Subscription_plan__c']);
        $this->assertEquals(125, $customFields['Subscription_price__c']);
        $this->assertEquals(100, $customFields['Setup_fee__c']);
        $this->assertEquals('test123', $customFields['Coupon__c']);
    }

    public function test_it_can_update_the_stage_of_a_project(): void
    {
        $integration = new Integration(
            Uuid::uuid4(),
            IntegrationType::SearchApi,
            'Test Integration',
            'Test Integration description',
            Uuid::uuid4(),
            IntegrationStatus::Draft,
            IntegrationPartnerStatus::THIRD_PARTY,
        );

        $insightlyId = $this->insightlyClient->projects()->create($integration);
        $this->assertNotEmpty($insightlyId);

        $this->insightlyClient->projects()->updateStage($insightlyId, ProjectStage::LIVE);

        $this->insightlyClient->projects()->delete($insightlyId);
    }

    public function test_it_can_link_an_opportunity_to_a_project(): void
    {
        $integration = new Integration(
            Uuid::uuid4(),
            IntegrationType::SearchApi,
            'Test Integration',
            'Test Integration description',
            Uuid::uuid4(),
            IntegrationStatus::Draft,
            IntegrationPartnerStatus::THIRD_PARTY,
        );

        $insightlyOpportunityId = $this->insightlyClient->opportunities()->create($integration);
        $this->assertNotEmpty($insightlyOpportunityId);

        $insightlyProjectId = $this->insightlyClient->projects()->create($integration);
        $this->assertNotEmpty($insightlyProjectId);

        $this->insightlyClient->projects()->linkOpportunity($insightlyProjectId, $insightlyOpportunityId);

        $projectAsArray = $this->insightlyClient->projects()->get($insightlyProjectId);

        $this->assertEquals($insightlyProjectId, $projectAsArray['LINKS'][0]['OBJECT_ID']);
        $this->assertEquals('Project', $projectAsArray['LINKS'][0]['OBJECT_NAME']);
        $this->assertEquals($insightlyOpportunityId, $projectAsArray['LINKS'][0]['LINK_OBJECT_ID']);
        $this->assertEquals('Opportunity', $projectAsArray['LINKS'][0]['LINK_OBJECT_NAME']);

        $this->insightlyClient->opportunities()->delete($insightlyOpportunityId);
        $this->insightlyClient->projects()->delete($insightlyProjectId);
    }

    public function test_it_can_link_a_contact_to_an_opportunity(): void
    {
        $integration = new Integration(
            Uuid::uuid4(),
            IntegrationType::SearchApi,
            'Test Integration',
            'Test Integration description',
            Uuid::uuid4(),
            IntegrationStatus::Draft,
            IntegrationPartnerStatus::THIRD_PARTY,
        );

        $contact = new Contact(
            Uuid::uuid4(),
            Uuid::uuid4(),
            'jane.doe@anonymous.com',
            ContactType::Technical,
            'Jane',
            'Doe'
        );

        $insightlyOpportunityId = $this->insightlyClient->opportunities()->create($integration);
        $result = $this->insightlyClient->opportunities()->get($insightlyOpportunityId);
        $this->assertEquals($insightlyOpportunityId, $result['OPPORTUNITY_ID']);

        $insightlyContactId = $this->insightlyClient->contacts()->create($contact);
        $result = $this->insightlyClient->contacts()->get($insightlyContactId);
        $this->assertEquals($insightlyContactId, $result['CONTACT_ID']);

        try {
            $this->insightlyClient->opportunities()->linkContact(
                $insightlyOpportunityId,
                $insightlyContactId,
                ContactType::Technical
            );

            $opportunityAsArray = $this->waitFor(
                fn () => $this->insightlyClient->opportunities()->get($insightlyOpportunityId),
                static fn (array $opportunity) => ($opportunity['LINKS'] ?? []) !== []
            );

            $this->assertEquals(Role::Technical->value, $opportunityAsArray['LINKS'][0]['ROLE']);
            $this->assertEquals(ResourceType::Contact->name, $opportunityAsArray['LINKS'][0]['LINK_OBJECT_NAME']);
            $this->assertEquals($insightlyContactId, $opportunityAsArray['LINKS'][0]['LINK_OBJECT_ID']);
            $this->assertEquals(ResourceType::Opportunity->name, $opportunityAsArray['LINKS'][0]['OBJECT_NAME']);
            $this->assertEquals($insightlyOpportunityId, $opportunityAsArray['LINKS'][0]['OBJECT_ID']);
        } finally {
            $this->insightlyClient->opportunities()->delete($insightlyOpportunityId);
            $this->insightlyClient->contacts()->delete($insightlyContactId);
        }
    }

    public function test_it_can_create_an_organization(): void
    {
        $organizationId = Uuid::uuid4();

        $organization = new Organization(
            $organizationId,
            'Test Organization',
            'facturatie@publiq.be',
            null,
            new Address(
                'Henegouwenkaai 41-43',
                '1080',
                'Brussel',
                'België'
            )
        );

        $insightlyId = $this->insightlyClient->organizations()->create($organization);
        $this->assertNotEmpty($insightlyId);

        $this->insightlyClient->organizations()->delete($insightlyId);
    }

    public function test_it_can_update_an_organization(): void
    {
        $organizationId = Uuid::uuid4();

        $organization = new Organization(
            $organizationId,
            'Test Organization',
            'facturatie@publiq.be',
            null,
            new Address(
                'Henegouwenkaai 41-43',
                '1080',
                'Brussel',
                'België'
            )
        );

        $insightlyId = $this->insightlyClient->organizations()->create($organization);
        $this->assertNotEmpty($insightlyId);

        $updatedOrganization = new Organization(
            $organizationId,
            'Updated Organization',
            'invoicing@publiq.be',
            null,
            new Address(
                'Sluisstraat 1',
                '3000',
                'Leuven',
                'België'
            )
        );
        try {
            $this->insightlyClient->organizations()->update($updatedOrganization, $insightlyId);

            $organizationAsArray = $this->waitFor(
                fn () => Json::decodeAssociatively(
                    $this->insightlyClient->sendRequest(new Request('GET', 'Organisations/' . $insightlyId))
                        ->getBody()->getContents()
                ),
                static fn (array $organization) => $organization['ORGANISATION_NAME'] === 'Updated Organization'
                    && in_array('invoicing@publiq.be', array_column($organization['CUSTOMFIELDS'] ?? [], 'FIELD_VALUE'), true)
            );

            $this->assertEquals('Updated Organization', $organizationAsArray['ORGANISATION_NAME']);
            $this->assertEquals('Sluisstraat 1', $organizationAsArray['ADDRESS_BILLING_STREET']);
            $this->assertEquals('3000', $organizationAsArray['ADDRESS_BILLING_POSTCODE']);
            $this->assertEquals('Leuven', $organizationAsArray['ADDRESS_BILLING_CITY']);
            $customFields = array_column($organizationAsArray['CUSTOMFIELDS'], 'FIELD_VALUE', 'FIELD_NAME');
            $this->assertEquals('invoicing@publiq.be', $customFields['Email_boekhouding__c']);
        } finally {
            $this->insightlyClient->organizations()->delete($insightlyId);
        }
    }
}
