create table asset_managers
(
    asset_managers_id int auto_increment
        primary key,
    asset_types_id    int          null,
    user_id           int          null,
    email             varchar(200) null,
    deleted           int default 0 not null
);
