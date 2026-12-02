create table asset_field_groups
(
    asset_field_groups_id int auto_increment
        primary key,
    title                 varchar(255)  not null,
    qr_note               text          null comment 'a note that appears on the QR code view',
    asset_types_id        int           not null,
    asset_type_field_ids  varchar(255)  not null comment 'comma-delimited list of asset_field_ids',
    featured              int default 0 not null comment 'If marked "1", the form''s results will be featured in the asset description.',
    is_loggable           int default 0 not null,
    deleted               int default 0 not null
);