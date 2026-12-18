INSERT IGNORE INTO `la_app_api` (`app_code`,`api_path`,`api_method`,`permission_key`,`scene`,`need_login`,`need_role_permission`,`status`,`create_time`,`update_time`) VALUES
('aigc_llm','app.aigc_llm.agent/pinSession','POST','aigc_llm:agent:pinSession:user','user',1,0,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP());
