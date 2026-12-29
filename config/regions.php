<?php

/*
| Regional sites. `ng` is the main site (Nigeria and everywhere else), `uk` is
| the Agrisiti Learn site at /uk. See App\Support\Region.
*/
return [
    /*
    | The one region this copy and its database serve; null = every region from
    | one database (local development). On the server the UK has its own copy and
    | database beside the main one: bootstrap/region.php, deploy/uk/README.md.
    */
    'only' => env('APP_REGION') ?: (is_file(dirname(base_path()) . '/agrisiti-uk/.ready') ? 'ng' : null),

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
