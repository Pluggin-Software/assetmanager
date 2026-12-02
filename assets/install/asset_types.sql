create table asset_types
(
    asset_types_id      int auto_increment
        primary key,
    title               varchar(255)           null,
    description         mediumtext             null,
    fa_icon             varchar(200)           null,
    user_id             int                    null,
    restricted_to_roles varchar(200)           null,
    can_checkout        int                    null,
    alt_checkout_form   varchar(255)           null,
    asset_locations     text                   null comment 'a list of locations for asset to choose from for storage',
    locker_integration  binary(1) default 0x30 not null comment '1=locker is integrated (uses locker module), 0=locker NOT integrated',
    checkout_roles      varchar(255)           null,
    date_added          timestamp              null,
    date_updated        timestamp              null,
    deleted             int                    null
);