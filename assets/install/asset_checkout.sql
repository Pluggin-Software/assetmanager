create table asset_checkout
(
    asset_checkout_id  int auto_increment
        primary key,
    assets_id          int                                 not null,
    submitter_user_id  int                                 null,
    user_id            int       default 0                 null,
    users_external_id  int       default 0                 not null comment 'For signing up external users. refers to users_external table',
    from_date          timestamp                           not null,
    to_date            timestamp                           null comment 'NULL = indefinite: an owner assignment, open until unassigned',
    indefinite_lease   int       default 0                 not null,
    checkout_reason    varchar(255)                        null,
    requires_auth      int       default 0                 not null,
    authorized_user_id int       default 0                 not null,
    deny_reason        text                                null,
    mdsg_accounts_id   int                                 null,
    google_calendar_id varchar(255)                        null,
    date_added         datetime  default CURRENT_TIMESTAMP not null,
    date_updated       timestamp default CURRENT_TIMESTAMP not null,
    deleted            int       default 0                 null
);