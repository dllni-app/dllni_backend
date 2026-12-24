<?php

declare(strict_types=1);

return [
    // One deployed cleaning contract: published V3, signed pricing and
    // verified electronic collection. These are not rollout options.
    // Compatibility keys remain for isolated historical-contract tests.
    'read_enabled' => true,
    'approved_publication_digest' => null,
    'admin_publication_enabled' => true,
    'cash_quote_enabled' => (bool) env('CLEANING_V3_CASH_QUOTE_ENABLED', false),
    // Per-booking selection, disabled until COD settlement and release checks pass.
    'dual_payment_enabled' => (bool) env('CLEANING_V3_DUAL_PAYMENT_ENABLED', false),
    // Independent cash custodian's Ed25519 public key; no private key here.
    'treasury_provider' => env('CLEANING_V3_TREASURY_PROVIDER'),
    'treasury_public_key' => env('CLEANING_V3_TREASURY_PUBLIC_KEY'),
    'cash_settlement_enabled' => (bool) env('CLEANING_V3_CASH_SETTLEMENT_ENABLED', false),
    'operational_admission_enabled' => true,
    'renderer_schema_version' => 3,
    'min_renderer_revision' => 1,
    'new_quote_archive_enabled' => true,
    'new_booking_admission_enabled' => true,
    'independent_daily_bookings_enabled' => true,
    // Availability of the admission workflow is not evidence of funding or
    // commercial readiness; its existing checks must still pass.
    'operational_approval_enabled' => true,
    'qa_enabled' => false,
    'qa_signing_key' => null,
];
