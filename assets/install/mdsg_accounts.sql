create table mdsg_accounts
(
    mdsg_accounts_id int auto_increment
        primary key,
    account_number   varchar(30)               null,
    account_title    varchar(255)              null,
    account_closed   binary(1) default 0x30    not null,
    deleted          binary(1) default 0x30    not null,
    constraint kfs_number_2
        unique (account_number)
)
    engine = InnoDB
    charset = utf8mb4
    row_format = DYNAMIC;
