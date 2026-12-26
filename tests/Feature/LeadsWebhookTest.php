<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LeadsWebhookTest extends TestCase
{
    use RefreshDatabase;

    public function test_rejects_request_without_valid_token(): void
    {
        config()->set('services.leads_webhook.token', 'expected-token');

        $this->postJson('/api/leads/webhook', [
            'bedrijfsnaam' => 'Posthumuswinkel Test BV',
            'contactnaam' => 'Jan Jansen',
            'email' => 'jan@example.test',
        ])->assertStatus(401);
    }

    public function test_accepts_json_payload_and_creates_lead(): void
    {
        config()->set('services.leads_webhook.token', 'expected-token');

        User::factory()->create([
            'active' => true,
            'role' => 'admin',
        ]);

        $response = $this->withHeader('X-Webhook-Token', 'expected-token')
            ->postJson('/api/leads/webhook', [
                'bedrijfsnaam' => 'Posthumuswinkel Test BV',
                'contactnaam' => 'Jan Jansen',
                'email' => 'jan@example.test',
                'telefoon' => '0612345678',
                'plaats' => 'Utrecht',
                'bericht' => 'Demo aanvraag via website.',
                'bron' => 'website_formulier',
            ]);

        $response
            ->assertOk()
            ->assertJson([
                'message' => 'OK',
            ])
            ->assertJsonStructure([
                'garage_company_id',
            ]);

        $this->assertDatabaseHas('garage_companies', [
            'bedrijfsnaam' => 'Posthumuswinkel Test BV',
            'hoofd_email' => 'jan@example.test',
            'plaats' => 'Utrecht',
            'bron' => 'website_formulier',
        ]);

        $this->assertDatabaseHas('customer_persons', [
            'email' => 'jan@example.test',
            'is_primary' => 1,
            'active' => 1,
        ]);

        $this->assertDatabaseHas('activities', [
            'titel' => 'Demo aangevraagd (webhook)',
        ]);
    }

    /** @return array{0:string,1:string}[] */
    public static function statussen(): array
    {
        return [
            'actieve klant' => ['actief', 'actief'],
            'gepauzeerde klant' => ['gepauzeerd', 'gepauzeerd'],
            'lopende demo' => ['proefperiode', 'proefperiode'],
            'geplande demo' => ['demo_gepland', 'demo_gepland'],
            'verloren lead' => ['verloren', 'demo_aangevraagd'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('statussen')]
    public function test_repeat_request_does_not_reset_customers(string $status, string $verwacht): void
    {
        config()->set('services.leads_webhook.token', 'expected-token');
        $admin = User::factory()->create(['active' => true, 'role' => 'admin']);
        $company = \App\Models\GarageCompany::create([
            'bedrijfsnaam' => 'Garage Vast', 'hoofd_email' => 'info@garagevast.test', 'hoofd_telefoon' => '0201234567', 'plaats' => 'Almere',
            'bron' => 'telefoon', 'status' => $status, 'demo_aangevraagd_op' => '2026-01-05 10:00:00', 'created_by' => $admin->id,
        ]);

        $this->withHeader('X-Webhook-Token', 'expected-token')->postJson('/api/leads/webhook', [
            'bedrijfsnaam' => 'Garage Vast', 'contactnaam' => 'Piet', 'email' => 'info@garagevast.test', 'telefoon' => '0699999999', 'plaats' => 'Elders',
        ])->assertOk()->assertJson(['garage_company_id' => $company->id]);

        $company->refresh();
        $this->assertSame($verwacht, $company->status->value);
        if ($verwacht === $status) {
            $this->assertSame(['0201234567', 'Almere', 'telefoon', '2026-01-05'], [$company->hoofd_telefoon, $company->plaats, $company->bron->value, $company->demo_aangevraagd_op->toDateString()]);
        }
        $this->assertDatabaseHas('activities', ['garage_company_id' => $company->id, 'type' => 'demo']);
    }
}
