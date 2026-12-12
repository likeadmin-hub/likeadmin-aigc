UPDATE `la_dev_crontab`
SET `status` = 2, `error` = '', `update_time` = UNIX_TIMESTAMP()
WHERE `command` = 'storage:sync-builtin' AND `system` = 1
  AND `status` <> 2 AND (`delete_time` IS NULL OR `delete_time` = 0);
