create table asset_field
(
    asset_field_id int auto_increment
        primary key,
    asset_types_id int           not null,
    _fieldinput_   varchar(200)  not null,
    form_label     varchar(200)  not null,
    form_type      varchar(200)  not null,
    form_options   text          null,
    form_required  int default 0 not null,
    roles_allowed  varchar(255)  null,
    is_loggable    int default 0 not null,
    deleted        int default 0 not null,
    key_detail     tinyint default 0 not null comment '1 = one of the (up to three) details its type shows in the asset list'
);