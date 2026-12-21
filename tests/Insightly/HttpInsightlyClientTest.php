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
use App\Insightly\Serializers\CustomFields\InvoiceEmailSerializer;
use GuzzleHttp\Client;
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

        while (true) {
            $result = $read();
            if ($isReady($result) || time() >= $deadline) {
                return $result;
            }
            sleep(2);
        }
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

        $insightlyOpportunityId = $insightlyContactId = $insightlyOrganizationId = $insightlyProjectId = null;

        try {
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

            // The coupon is the last write, so once it shows up the links show what that write left behind
            $projectAsArray = $this->waitFor(
                fn () => $this->insightlyClient->projects()->get($insightlyProjectId),
                static fn (array $project) => in_array('Coupon__c', array_column($project['CUSTOMFIELDS'] ?? [], 'FIELD_NAME'), true)
                    && count($project['LINKS'] ?? []) === 3
            );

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
        } finally {
            if ($insightlyProjectId !== null) {
                $this->insightlyClient->projects()->delete($insightlyProjectId);
            }
            if ($insightlyOrganizationId !== null) {
                $this->insightlyClient->organizations()->delete($insightlyOrganizationId);
            }
            if ($insightlyContactId !== null) {
                $this->insightlyClient->contacts()->delete($insightlyContactId);
            }
            if ($insightlyOpportunityId !== null) {
                $this->insightlyClient->opportunities()->delete($insightlyOpportunityId);
            }
        }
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

        try {
            $this->insightlyClient->projects()->linkOpportunity($insightlyProjectId, $insightlyOpportunityId);

            $projectAsArray = $this->waitFor(
                fn () => $this->insightlyClient->projects()->get($insightlyProjectId),
                static fn (array $project) => ($project['LINKS'] ?? []) !== []
            );

            $this->assertEquals($insightlyProjectId, $projectAsArray['LINKS'][0]['OBJECT_ID']);
            $this->assertEquals('Project', $projectAsArray['LINKS'][0]['OBJECT_NAME']);
            $this->assertEquals($insightlyOpportunityId, $projectAsArray['LINKS'][0]['LINK_OBJECT_ID']);
            $this->assertEquals('Opportunity', $projectAsArray['LINKS'][0]['LINK_OBJECT_NAME']);
        } finally {
            $this->insightlyClient->opportunities()->delete($insightlyOpportunityId);
            $this->insightlyClient->projects()->delete($insightlyProjectId);
        }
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

            $invoiceEmail = static fn (array $organization): ?string => array_column(
                $organization['CUSTOMFIELDS'] ?? [],
                'FIELD_VALUE',
                'FIELD_NAME'
            )[InvoiceEmailSerializer::CUSTOM_FIELD_INVOICE_EMAIL] ?? null;

            $organizationAsArray = $this->waitFor(
                fn () => $this->insightlyClient->organizations()->get($insightlyId),
                static fn (array $organization) => $organization['ORGANISATION_NAME'] === 'Updated Organization'
                    && $invoiceEmail($organization) === 'invoicing@publiq.be'
            );

            $this->assertEquals('Updated Organization', $organizationAsArray['ORGANISATION_NAME']);
            $this->assertEquals('Sluisstraat 1', $organizationAsArray['ADDRESS_BILLING_STREET']);
            $this->assertEquals('3000', $organizationAsArray['ADDRESS_BILLING_POSTCODE']);
            $this->assertEquals('Leuven', $organizationAsArray['ADDRESS_BILLING_CITY']);
            $this->assertEquals('invoicing@publiq.be', $invoiceEmail($organizationAsArray));
        } finally {
            $this->insightlyClient->organizations()->delete($insightlyId);
        }
    }
}
