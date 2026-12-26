<?php

namespace App\Services\Leads;

use App\Enums\ActivityType;
use App\Enums\GarageCompanySource;
use App\Enums\GarageCompanyStatus;
use App\Models\Activity;
use App\Models\CustomerPerson;
use App\Models\GarageCompany;
use App\Models\User;
use App\Services\Push\PushNotifier;
use Illuminate\Support\Facades\DB;

class LeadIngestor
{
    /** In deze statussen verandert een nieuwe aanvraag niets aan de klantgegevens. */
    private const BESCHERMDE_STATUSSEN = [
        GarageCompanyStatus::Actief,
        GarageCompanyStatus::Gepauzeerd,
        GarageCompanyStatus::Proefperiode,
        GarageCompanyStatus::DemoGepland,
    ];

    /**
     * @param  array{bedrijfsnaam:string,contactnaam?:string,email:string,telefoon?:string,plaats?:string,bericht?:string,bron?:string}  $data
     */
    public function ingest(array $data, string $kanaal, ?string $raw = null): GarageCompany
    {
        $admin = User::query()
            ->where('role', 'admin')
            ->orderBy('id')
            ->firstOrFail();

        $company = DB::transaction(function () use ($data, $kanaal, $raw, $admin) {
            $company = GarageCompany::query()
                ->where('bedrijfsnaam', $data['bedrijfsnaam'])
                ->where('hoofd_email', $data['email'])
                ->first();

            $bron = isset($data['bron'])
                ? GarageCompanySource::from($data['bron'])
                : ($company?->bron ?? GarageCompanySource::WebsiteFormulier);

            $attributes = [
                'bedrijfsnaam' => $data['bedrijfsnaam'],
                'hoofd_email' => $data['email'],
                'hoofd_telefoon' => $data['telefoon'] ?? ($company?->hoofd_telefoon ?? 'Onbekend'),
                'plaats' => $data['plaats'] ?? ($company?->plaats ?? 'Onbekend'),
                'bron' => $bron,
                'status' => GarageCompanyStatus::DemoAangevraagd,
                'demo_aangevraagd_op' => now(),
            ];

            // Een klant of lopende demo mag niet terugvallen naar "Demo aangevraagd" doordat iemand het formulier opnieuw invult.
            $beschermd = $company !== null && in_array($company->status, self::BESCHERMDE_STATUSSEN, true);

            if ($beschermd) {
                // Niets wijzigen; de aanvraag komt hieronder wel op de tijdlijn.
            } elseif ($company) {
                $company->fill($attributes)->save();
            } else {
                $company = GarageCompany::create([
                    ...$attributes,
                    'created_by' => $admin->id,
                ]);
            }

            $contactnaam = trim((string) ($data['contactnaam'] ?? ''));
            if ($contactnaam !== '' && ! $beschermd) {
                [$voornaam, $achternaam] = $this->splitName($contactnaam);

                $person = CustomerPerson::query()
                    ->where('garage_company_id', $company->id)
                    ->where('email', $data['email'])
                    ->first();

                $personAttributes = [
                    'garage_company_id' => $company->id,
                    'voornaam' => $voornaam,
                    'achternaam' => $achternaam,
                    'email' => $data['email'],
                    'telefoon' => $data['telefoon'] ?? $person?->telefoon,
                    'is_primary' => true,
                    'active' => true,
                ];

                if ($person) {
                    $person->fill($personAttributes)->save();
                } else {
                    $newPerson = CustomerPerson::create($personAttributes);

                    CustomerPerson::query()
                        ->where('garage_company_id', $company->id)
                        ->whereKeyNot($newPerson->id)
                        ->update(['is_primary' => false]);
                }
            }

            $inhoud = $data['bericht'] ?? null;
            if ($raw) {
                $inhoud = trim(($inhoud ? $inhoud."\n\n" : '')."--- RAW ---\n".$raw);
            }

            Activity::create([
                'garage_company_id' => $company->id,
                'type' => ActivityType::Demo,
                'titel' => $beschermd ? "Formulier opnieuw ingevuld ({$kanaal})" : "Demo aangevraagd ({$kanaal})",
                'inhoud' => $inhoud,
                'created_by' => $admin->id,
            ]);

            return $company;
        });

        $this->pushNewLead($company, $kanaal);

        return $company;
    }

    /** Pushmelding voor admins; mag het binnenhalen van de lead nooit verstoren. */
    private function pushNewLead(GarageCompany $company, string $kanaal): void
    {
        try {
            $plaats = trim((string) $company->plaats);
            $body = $company->bedrijfsnaam
                .($plaats !== '' && mb_strtolower($plaats) !== 'onbekend' ? ' uit '.$plaats : '')
                .match ($kanaal) {
                    'webhook' => ' via het websiteformulier.',
                    'imap' => ' via de mailbox.',
                    default => '.',
                };

            app(PushNotifier::class)->notifyAdmins(
                PushNotifier::TYPE_LEAD,
                'Nieuwe demo-aanvraag',
                $body,
                route('crm.garage_companies.show', ['garageCompany' => $company->id], false),
                'lead-'.$company->id,
            );
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * @return array{0:string,1:string}
     */
    private function splitName(string $fullName): array
    {
        $name = trim(preg_replace('/\s+/', ' ', $fullName) ?? $fullName);
        if ($name === '') {
            return ['Onbekend', ''];
        }

        $parts = explode(' ', $name);
        if (count($parts) === 1) {
            return [$parts[0], ''];
        }

        $voornaam = array_shift($parts);
        $achternaam = implode(' ', $parts);

        return [$voornaam, $achternaam];
    }
}
