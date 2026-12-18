<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'd365' => [
        'enabled' => (bool) env('D365_ENABLED', false),
        'environment_url' => env('D365_ENVIRONMENT_URL'),
        'tenant_id' => env('D365_TENANT_ID'),
        'client_id' => env('D365_CLIENT_ID'),
        'client_secret' => env('D365_CLIENT_SECRET'),
        'company' => env('D365_COMPANY', 'BP'),
        'entity_name' => env('D365_ENTITY_NAME', 'GeneralJournalAccountEntryBiEntities'),
    ],

    'google_sheets' => [
        'enabled' => (bool) env('GOOGLE_SHEETS_ENABLED', false),
        'spreadsheet_id' => env('GOOGLE_SHEETS_SPREADSHEET_ID'),
        'sheet_name' => env('GOOGLE_SHEETS_SHEET_NAME', 'Produksi'),
        'credentials_path' => env('GOOGLE_SHEETS_CREDENTIALS_PATH'),
        'gid' => env('GOOGLE_SHEETS_GID', '298998208'),
        'auto_sync_enabled' => (bool) env('GOOGLE_SHEETS_AUTO_SYNC_ENABLED', false),
        'auto_sync_interval_minutes' => 5,
        'equipment_sheet_name' => env('GOOGLE_SHEETS_EQUIPMENT_SHEET_NAME', 'Inhouse Mining - prod'),
        'equipment_db_sheet_name' => env('GOOGLE_SHEETS_EQUIPMENT_DB_SHEET_NAME', 'DB'),
        'equipment_inventory_path' => env('EQUIPMENT_INVENTORY_PATH', base_path('../data/equipment_inventory.json')),
    ],

];
