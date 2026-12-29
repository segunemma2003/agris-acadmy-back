<?php

/*
| Regional sites. `ng` is the main site (Nigeria and everywhere else), `uk` is
| the Agrisiti Learn site at /uk. See App\Support\Region.
*/
return [
    /*
    | Set when this server and its database serve one region only (the UK has its
    | own, in London). Requests for another region are then refused. Leave empty
    | to serve every region from one database.
    */
    'only' => env('APP_REGION') ?: null,

    // The admin panel of the other region's server, linked from this one
    'other_admin_url' => env('OTHER_ADMIN_URL') ?: null,

    // Used once by `php artisan admin:ensure` on a new server
    'first_admin' => ['email' => env('FIRST_ADMIN_EMAIL'), 'password' => env('FIRST_ADMIN_PASSWORD')],

    'ng' => [
        'site_name' => 'Agrisiti Academy',
        'country' => 'Nigeria',
        'registration_open' => true,
    ],
    'uk' => [
        'site_name' => 'Agrisiti Learn',
        // Website enquiries are saved, and emailed here as well
        'enquiry_email' => env('UK_ENQUIRY_EMAIL', 'info@agrisiti.com'),
        'country' => 'United Kingdom',
        // Stays closed until the UK privacy notice is approved and published.
        'registration_open' => (bool) env('UK_REGISTRATION_OPEN', false),
        // Scottish council areas, then the rest of the UK
        'places' => [
            'Aberdeen City', 'Aberdeenshire', 'Angus', 'Argyll and Bute', 'City of Edinburgh', 'Clackmannanshire',
            'Dumfries and Galloway', 'Dundee City', 'East Ayrshire', 'East Dunbartonshire', 'East Lothian', 'East Renfrewshire',
            'Falkirk', 'Fife', 'Glasgow City', 'Highland', 'Inverclyde', 'Midlothian', 'Moray', 'Na h-Eileanan Siar',
            'North Ayrshire', 'North Lanarkshire', 'Orkney Islands', 'Perth and Kinross', 'Renfrewshire', 'Scottish Borders',
            'Shetland Islands', 'South Ayrshire', 'South Lanarkshire', 'Stirling', 'West Dunbartonshire', 'West Lothian',
            'England', 'Wales', 'Northern Ireland',
        ],
    ],
];
