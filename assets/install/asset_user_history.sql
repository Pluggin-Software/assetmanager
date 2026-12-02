create table if not exists asset_user_history
(
    asset_user_history_id int auto_increment
        primary key,
    asset_id              int  not null,
    user_id               int  not null,
    date_assigned         date not null
)
    comment 'a record of who was assigned what asset on what date' charset = utf8;
