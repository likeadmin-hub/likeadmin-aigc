<?php
return [
    // 系统版本号
    'version' => '1.0.471',
    // 由发布代码声明，清理 runtime 时不会丢失。
    'deployment_mode' => 'canonical',
    'project_name' => 'Likeadmin-SaaS版',

    // 官网
    'website' => [
        'name' => env('project.web_name', '贵州猿创科技有限责任公司'), // 网站名称
        'url' => env('project.web_url', ''), // 网站地址
        'shop_name' => '贵州猿创科技有限责任公司', // 商城名称
        'shop_logo' => 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/aaa858520e79e6a93540e5ca06dcb75360f0f1f12ab0839f65e0895bc6f3bcf6.png', // 商城图标
        'pc_logo' => 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/88ecc9cf6d6311927d151a2e0facc5cbb80033fe5d355d464d287c3ccaa5fd4e.png', // pc_logo
        'pc_ico' => 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/95585adf5057c2b3380792fcfb007e36b8ade44f48137991015d336498783fba.png', // pc_ico
        'pc_title' => '贵州猿创科技有限责任公司', // PC网站标题
        'pc_keywords' => '贵州猿创科技有限责任公司,后台管理系统', // PC网站关键词
        'pc_desc' => '贵州猿创科技有限责任公司', // PC网站描述
        'h5_favicon' => 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/95585adf5057c2b3380792fcfb007e36b8ade44f48137991015d336498783fba.png', // 网站图标
    ],

    // 租户端
    'tenant' => [
        'admin_avatar' => 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/aaa858520e79e6a93540e5ca06dcb75360f0f1f12ab0839f65e0895bc6f3bcf6.png',
        'name' => env('project.web_name', 'SaaS租户端'), // 网站名称
        'url' => env('project.web_url', ''), // 网站地址
        'login_image' => 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/0da1d497927bd48c03a7705c5d63c1815cf5c0a525dd24654eaea912d1b461ae.png',
        'web_logo' => 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/a5237bf92684f6035d7a7c58879b74472466d2eb8d286a78d1d6d975d6392802.jpg', // 网站logo
        'web_favicon' => 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/95585adf5057c2b3380792fcfb007e36b8ade44f48137991015d336498783fba.png', // 网站图标
    ],

    // 平台端
    'platform' => [
        'admin_avatar' => 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/35a07b05d367a7217145c07fd5e3b439990e4e499f4a6ae6e0fc90abb32c199f.png',
        'name' => env('project.web_name', 'SaaS平台端'), // 网站名称
        'url' => env('project.web_url', ''), // 网站地址
        'login_image' => 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/bfc81f858ae2fa61da29202bb31bc28ccfc4f2107a723ec2dddfcafc7fd92f1a.jpg',
        'web_logo_light' => 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/6bdb862fcce20de8a5fd0d315de754dc9c21286faa894ae648b299f57d9e4812.png', // 网站logo
        'web_logo_dark' => 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/e35c0c9b42f82d8635f7daa3e36d0a271be7fede93a68a853553ef941769464b.png', // 网站logo
        'web_favicon' => 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/dad23db8442bb85c09947f97b564f126c08b2604bc3a3c71ce0bf474e749280e.png', // 网站图标
    ],

    // 后台登录
    'admin_login' => [
        // 管理后台登录限制 0-不限制 1-需要限制
        'login_restrictions' => 1,
        // 限制密码错误次数
        'password_error_times' => 5,
        // 限制禁止多少分钟不能登录
        'limit_login_time' => 30,
    ],

    // 唯一标识，密码盐、路径加密等
    'unique_identification' => env('project.unique_identification', 'likeadmin'),

    // 默认版权备案
    'copyright' => [
        'config' => [
            [
                'key' => '贵州猿创科技有限责任公司',
                'value' => '',
            ],
        ],
    ],

    // 默认密码
    'default_password' => env('project.default_password', '123456'),

    //平台端访问路径
    'http_host' => env('project.http_host', ''),

    // 平台管理员token（登录令牌）配置
    'admin_token' => [
        'expire_duration' => 3600 * 8,//管理后台token过期时长(单位秒）
        'be_expire_duration' => 3600,//管理后台token临时过期前时长，自动续期
    ],

    // 租户后台管理员token（登录令牌）配置
    'tenant_token' => [
        'expire_duration' => 3600 * 8,//管理后台token过期时长(单位秒）
        'be_expire_duration' => 3600,//管理后台token临时过期前时长，自动续期
    ],

    // 商城用户token（登录令牌）配置
    'user_token' => [
        'expire_duration' => 3600 * 8,//用户token过期时长(单位秒）
        'be_expire_duration' => 3600,//用户token临时过期前时长，自动续期
    ],

    // 列表页
    'lists' => [
        'page_size_max' => 25000,//列表页查询数量限制（列表页每页数量、导出每页数量）
        'page_size' => 25, //默认每页数量
    ],

    // 各种默认图片
    'default_image' => [
        'admin_avatar' => 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/35a07b05d367a7217145c07fd5e3b439990e4e499f4a6ae6e0fc90abb32c199f.png',
        'user_avatar' => 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/dbceaaf16754c3f552a3619fe0cf8e1738213f41c25a8313378e55b670f4844e.png',
        'qq_group' => 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/3084d3167e6335003e01bf2aafc830faf807eda21792793229aec39bd91a9777.png', // qq群
        'customer_service' => 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/1276d79b65c41d4d8af74dae0576f70c3e999a4f024e53c35afb7f381c7a0b52.png', // 客服
        'menu_admin' => 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/ab1ad9ae653d216bd96a4b0dab908baef8daf8aecb240442d796bab151bc9250.png',// 首页快捷菜单-管理员
        'menu_role' => 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/bad7305ca125e28ff17a552c99199407a1afedab75bf975a7b40d153291d93d4.png', // 首页快捷菜单-角色
        'menu_dept' => 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/90d466edc70b9a664cd7b9ba84788970d2a8245981dde296eee0036ae3229f86.png',// 首页快捷菜单-部门
        'menu_dict' => 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/fc6236b4bcab9ae84b6fe0f26bea8654764ba0e923d3512690f915bc6afb7591.png',// 首页快捷菜单-字典
        'menu_generator' => 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/d/menu_generator.png',// 首页快捷菜单-代码生成器
        'menu_auth' => 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/4694812b781b08e8481496c2acf9b5f29a55c549ef2f5092d964f3030fd7dcf7.png',// 首页快捷菜单-菜单权限
        'menu_web' => 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/3d639082a0131f70126383936f2ffa1253577b25b3ecb2ceaad62e893b912a6e.png',// 首页快捷菜单-网站信息
        'menu_file' => 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/f92b2d182bc9d4591601d44bc1d9e3fb896188acea93be46ef6473c1dcf75480.png',// 首页快捷菜单-素材中心
    ],

    // 文件上传限制 (图片)
    'file_image' => [
        'jpg', 'png', 'gif', 'jpeg', 'webp', 'ico', 'svg'
    ],

    // 文件上传限制 (视频)
    'file_video' => [
        'wmv', 'avi', 'mpg', 'mpeg', '3gp', 'mov', 'mp4', 'flv', 'f4v', 'rmvb', 'mkv'
    ],

    //上传文件的格式 (文件)
    'file_file' => [
        'zip','rar','txt','md','markdown','pdf','doc','docx','xls','xlsx','ppt','pptx','csv','txt','ftr','7z','gz',
        'mp3','wav','ogg','flac','aac','m4a','opus','webm'
    ],

    // 登录设置
    'login' => [
        // 登录方式：1-账号密码登录；2-手机短信验证码登录
        'login_way' => ['1', '2'],
        // 注册强制绑定手机 0-关闭 1-开启
        'coerce_mobile' => 1,
        // 第三方授权登录 0-关闭 1-开启
        'third_auth' => 1,
        // 微信授权登录 0-关闭 1-开启
        'wechat_auth' => 1,
        // 小程序微信手机号授权；未配置的租户维持原有授权流程
        'mnp_phone_auth' => 1,
        // qq授权登录 0-关闭 1-开启
        'qq_auth' => 0,
        // 登录政策协议 0-关闭 1-开启
        'login_agreement' => 1,
        // 新用户注册赠送 0-关闭 1-开启
        'register_bonus_status' => 0,
        // 新用户注册赠送点数
        'register_bonus_points' => 0,
    ],

    // 充值/计费展示
    'recharge' => [
        // 积分单位名称
        'point_unit' => '算力',
        // 点数不足处理：confirm-提示确认 redirect-强制跳转
        'insufficient_points_action' => 'confirm',
    ],

    // 后台装修
    'decorate' => [
        // 底部导航栏样式设置
        'tabbar_style' => ['default_color' => '#999999', 'selected_color' => '#c455ff'],
    ]

];
