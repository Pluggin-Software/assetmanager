create table assets
(
    assets_id        int auto_increment
        primary key,
    asset_types_id   int                                 not null,
    Bluesheets_id    int                                 null comment 'connected bluesheet, if any',
    user_id          int                                 not null comment 'owner: the user this asset is permanently assigned to; 0 = nobody. NOT who created it',
    title            varchar(255)                        null,
    image            varchar(255)                        null,
    description      text                                null,
    can_checkout     int       default 0                 not null comment '1=can checkout, 0=cannot checkout',
    asset_location   varchar(200)                        null comment 'choice from asset_locations in parent asset_types',
    requires_auth    int       default 0                 not null,
    mdsg_accounts_id int                                 not null,
    date_ordered     timestamp default CURRENT_TIMESTAMP not null,
    is_active        int       default 1                 not null,
    date_added       timestamp default CURRENT_TIMESTAMP not null,
    date_updated     timestamp default CURRENT_TIMESTAMP not null on update CURRENT_TIMESTAMP,
    deleted          int       default 0                 not null,
    search_text      longtext                            null comment 'plain text of everything known about the asset, for search; rebuilt by AssetManager::reindex_asset() on every save'
);
