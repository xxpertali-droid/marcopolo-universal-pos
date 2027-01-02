<?php

return [

    /*
    |--------------------------------------------------------------------------
    | MySQL client binaries directory
    |--------------------------------------------------------------------------
    |
    | Directory containing the `mysqldump` and `mysql` binaries used by
    | BackupService for database backups/restores. Leave empty to use the
    | platform default (Windows MySQL install path, then a PATH lookup).
    | On shared hosting where PHP's PATH does not include them, set e.g.
    | MYSQL_BIN_DIR=/usr/bin.
    |
    */

    'mysql_bin_dir' => env('MYSQL_BIN_DIR'),

    /*
    |--------------------------------------------------------------------------
    | Backup directory
    |--------------------------------------------------------------------------
    |
    | Where completed backups and their temporary work directories live.
    | Defaults to storage/app/backups (not web-accessible). Set BACKUP_DIR to
    | relocate it (e.g. an isolated directory per test run).
    |
    */

    'dir' => env('BACKUP_DIR'),

];
