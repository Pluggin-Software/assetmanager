<?php

declare(strict_types=0);

$config = [
    "version_number"=> '1.13.7',
    // templates render with Twig autoescape on (Templater::declares_autoescape())
    'autoescape' => true,
    "module_name"=> "Asset Manager",
    "author"=> "Kevin Bruce",
    "css"=> [
        "styles.css"
    ],
    "js"=> [
        "javascript.js",
        // draws the Reports page's charts; does nothing on any other page
        "reports.js"
    ],
    'db_tables'=>[
        'asset_checkout',
        'asset_field',
        'asset_field_groups',
        'asset_log',
        'asset_managers',
        'asset_types',
        'asset_user_history',
        'assets',
        // The projects an asset was bought against, and that a checkout is
        // charged to. Shared with Bluesheets, which administers it, and with
        // Checkout. All three declare it so that whichever is reached first on
        // a new site creates it — install_tables() only creates what is
        // missing, so the other two find it already there.
        'mdsg_accounts',
    ],
    'roles'=>[
        '[Asset Manager] Admin',
        '[Asset Manager] Type Manager',
        '[Asset Manager] Reports Manager',
        '[Asset Manager] User',
    ],
    // Shown in the welcome email sent to a new user account holding one of the
    // roles above. guide_method names a method on this module's class that
    // returns the user guide as HTML; guide_takes_roles hands that method the
    // recipient's roles from the list above, so it can send a reports manager
    // the reporting section and an admin the administration one. There is no
    // guide_roles here on purpose — every role gets a guide, just not the same
    // one.
    'welcome'=>[
        'title' => 'Asset Manager',
        'blurb' => 'Borrow and return shared equipment, vehicles and rooms, and keep their logs up to date.',
        // Deliberately empty: welcome-email.twig prints this straight into an
        // href, and a site-relative path in an email resolves against the mail
        // client's own document, not the site. The guide opens with the
        // absolute address, which the module builds at send time from the page
        // it is actually mounted on.
        'url'   => '',
        'guide_method' => 'guide_html',
        'guide_takes_roles' => true,
    ],
    // Declares this module's dashboard widget. use_class and the page it
    // belongs to are resolved at scan time rather than written here, because
    // both differ between environments.
    // See estuaries_modules\Dashboard::declared_widgets().
    'widget'=>[
        'title'  => 'Asset Manager',
        'method' => 'widget',
    ],
    // What the Reports page (1.12.0) reads, named by type title, form title
    // and field label: the ids are each database's own, and admins made them.
    // A name that matches nothing makes its tab say so; it is never guessed.
    'reports' => [
        // computers due for replacement this many years after date_ordered
        'replacement' => ['types' => ['Computers'], 'years' => 5],
        // miles from odometer readings; a reading more than max_trip past the
        // one below it starts a new run rather than counting as miles
        'mileage' => [
            'type' => 'State Vehicles', 'form' => 'Mileage Record', 'odometer' => 'Mileage',
            'gallons' => 'Gas: Gallons', 'cost' => 'Gas: cost', 'destination' => 'Destination', 'max_trip' => 1500,
        ],
        // a computer is overdue when its last checkup, or any date on it, is older
        'compliance' => [
            'type' => 'Computers', 'form' => 'Computer Checkup', 'months' => 12,
            'details' => 'Computer Details', 'breakdowns' => ['OS Type', 'Compliance Software'],
        ],
    ],
];
