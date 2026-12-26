<?php

return [
    // Zet op true als je admin 2FA toch wilt afdwingen.
    'require_admin_2fa' => (bool) env('CRM_REQUIRE_ADMIN_2FA', false),

    // Automatische taken (php artisan schedule:run). Standaard staat alleen de demo-mailreeks aan. Leads komen binnen via de webhook; de oude mailbox-import staat uit.
    'schedule' => [
        'leads_import' => (bool) env('CRM_SCHEDULE_LEADS_IMPORT', false),
        'reminders' => (bool) env('CRM_SCHEDULE_REMINDERS', false),
        'daily_checks' => (bool) env('CRM_SCHEDULE_DAILY_CHECKS', false),
        // Automatische demo-mailreeks (dag 2, 5, 13) via Microsoft Graph.
        'demo_sequence' => (bool) env('CRM_SCHEDULE_DEMO_SEQUENCE', true),
    ],

    // SEPA-machtiging via het Elementor-formulier op kivii.nl.
    'mandate_form_url' => env('CRM_MANDATE_FORM_URL', 'https://kivii.nl/incasso-machtiging/'),
    // Ontvangstmelding van ingevulde incassoformulieren (verstuurd via Microsoft Graph vanuit info@kivii.nl).
    'mandate_notify_email' => env('CRM_MANDATE_NOTIFY_EMAIL', 'info@kivii.nl'),
    'mandate_valid_days' => (int) env('CRM_MANDATE_VALID_DAYS', 30),
];
