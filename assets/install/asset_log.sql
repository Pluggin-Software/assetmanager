create table asset_log
(
    asset_log_id          int auto_increment
        primary key,
    assets_id             int           null,
    asset_field_id        int           null,
    asset_field_groups_id int           null,
    submission_instance   varchar(200)  not null comment 'a uuid identifying a submission instance that ties a group of fields together in a single submission instance for display at the same time.',
    user_id               int           null,
    date_logged           timestamp     null comment 'when this row was written — the row''s own stamp, and nothing else. Before 1.9 it was also the value of any date_picker field, which is why a date field could not be left blank.',
    date_value            datetime      null comment 'the answer to a date_picker field. NULL means unanswered — which is why it is nullable and why it is not the same column as date_logged. datetime rather than timestamp: a user-entered calendar date should be stored as written, not converted through the session time zone.',
    boolean               int default 0 not null,
    text                  varchar(255)  null,
    long_text             longtext      null,
    deleted               int default 0 null
);