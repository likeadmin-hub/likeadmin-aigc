DELETE FROM `la_app_api`
WHERE `app_code` = 'aigc_ppt'
  AND `api_path` IN (
    'app.aigc_ppt.task/design',
    'app.aigc_ppt.task/illustrate'
  );
