/*

 Target Server Type    : MySQL
 Target Server Version : 50729 (5.7.29)
 File Encoding         : 65001

 Date: 01/10/2024 14:18:29
*/

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- ----------------------------
-- Records of la_article
-- ----------------------------
BEGIN;
INSERT INTO `la_article_{tenantSn}`
VALUES (1,{tenantId} , 3, '让生活更精致！五款居家好物推荐，实用性超高', '##好物推荐🔥',
        '随着当代生活节奏的忙碌，很多人在闲暇之余都想好好的享受生活。随着科技的发展，也出现了越来越多可以帮助我们提升幸福感，让生活变得更精致的产品，下面周周就给大家盘点五款居家必备的好物，都是实用性很高的产品，周周可以保证大家买了肯定会喜欢。',
        'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/d/article01.png', '红花',
        '<p>拥有一台投影仪，闲暇时可以在家里直接看影院级别的大片，光是想想都觉得超级爽。市面上很多投影仪大几千，其实周周觉得没必要，选泰捷这款一千多的足够了，性价比非常高。</p><p>泰捷的专业度很高，在电视TV领域研发已经十年，有诸多专利和技术创新，荣获国内外多项技术奖项，拿下了腾讯创新工场投资，打造的泰捷视频TV端和泰捷电视盒子都获得了极高评价。</p><p>这款投影仪的分辨率在3000元内无敌，做到了真1080P高分辨率，也就是跟市场售价三千DLP投影仪一样的分辨率，真正做到了分毫毕现，像桌布的花纹、天空的云彩等，这些细节都清晰可见。</p><p>亮度方面，泰捷达到了850ANSI流明，同价位一般是200ANSI。这是因为泰捷为了提升亮度和LCD技术透射率低的问题，首创高功率LED灯源，让其亮度做到同价位最好。专业媒体也进行了多次对比，效果与3000元价位投影仪相当。</p><p>操作系统周周也很喜欢，完全不卡。泰捷作为资深音视频品牌，在系统优化方面有十年的研发经验，打造出的“零极”系统是业内公认效率最高、速度最快的系统，用户也评价它流畅度能一台顶三台，而且为了解决行业广告多这一痛点，系统内不植入任何广告。</p>',
        1, 2, 1, 0, 1663317759, 1727070911, NULL),
       (2, {tenantId}, 2, '埋葬UI设计师的坟墓不是内卷，而是免费模式', '',
        '本文从另外一个角度，聊聊作者对UI设计师职业发展前景的担忧，欢迎从事UI设计的同学来参与讨论，会有赠书哦',
        'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/d/article02.jpeg', '小明',
        '<p><br></p><p style=\"text-align: justify;\">一个职业，卷，根本就没什么大不了的，尤其是成熟且收入高的职业，不卷才不符合事物发展的规律。何况 UI 设计师的人力市场到今天也和 5 年前一样，还是停留在大型菜鸡互啄的场面。远不能和医疗、证券、教师或者演艺练习生相提并论。</p><p style=\"text-align: justify;\">真正会让我对UI设计师发展前景觉得悲观的事情就只有一件 —— 国内的互联网产品免费机制。这也是一个我一直以来想讨论的话题，就在这次写一写。</p><p style=\"text-align: justify;\">国内互联网市场的发展，是一部浩瀚的 “免费经济” 发展史。虽然今天免费已经是深入国内民众骨髓的认知，但最早的中文互联网也是需要付费的，网游也都是要花钱的。</p><p style=\"text-align: justify;\">只是自有国情在此，付费确实阻碍了互联网行业的扩张和普及，一批创业家就开始通过免费的模式为用户提供服务，从而扩大了自己的产品覆盖面和普及程度。</p><p style=\"text-align: justify;\">印象最深的就是免费急先锋周鸿祎，和现在鲜少出现在公众视野不同，一零年前他是当之无愧的互联网教主，因为他开发出了符合中国国情的互联网产品 “打法”，让 360 的发展如日中天。</p><p style=\"text-align: justify;\">就是他在自传中提到：</p><p style=\"text-align: justify;\">只要是在互联网上每个人都需要的服务，我们就认为它是基础服务，基础服务一定是免费的，这样的话不会形成价值歧视。就是说，只要这种服务是每个人都一定要用的，我一定免费提供，而且是无条件免费。增值服务不是所有人都需要的，这个比例可能会相当低，它只是百分之几甚至更少比例的人需要，所以这种服务一定要收费……</p><p style=\"text-align: justify;\">这就是互联网的游戏规则，它决定了要想建立一个有效的商业模式，就一定要有海量的用户基数……</p>',
        2, 4, 1, 0, 1663322854, 1727071178, NULL),
       (3, {tenantId}, 1, '金山电池公布“沪广深市民绿色生活方式”调查结果', '',
        '60%以上受访者认为高质量的10分钟足以完成“自我充电”', 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/d/article03.png',
        '中网资讯科技',
        '<p style=\"text-align: left;\"><strong>深圳，2021年10月22日）</strong>生活在一线城市的沪广深市民一向以效率见称，工作繁忙和快节奏的生活容易缺乏充足的休息。近日，一项针对沪广深市民绿色生活方式而展开的网络问卷调查引起了大家的注意。问卷的问题设定集中于市民对休息时间的看法，以及从对循环充电电池的使用方面了解其对绿色生活方式的态度。该调查采用随机抽样的模式，并对最终收集的1,500份有效问卷进行专业分析后发现，超过60%的受访者表示，在每天的工作时段能拥有10分钟高质量的休息时间，就可以高效“自我充电”。该调查结果反映出，在快节奏时代下，人们需要高质量的休息时间，也要学会利用高效率的休息方式和工具来应对快节奏的生活，以时刻保持“满电”状态。</p><p style=\"text-align: left;\">　　<strong>60%以上受访者认为高质量的10分钟足以完成“自我充电”</strong></p><p style=\"text-align: left;\">　　这次调查超过1,500人，主要聚焦18至85岁的沪广深市民，了解他们对于休息时间的观念及使用充电电池的习惯，结果发现：</p><p style=\"text-align: left;\">　　· 90%以上有工作受访者每天工作时间在7小时以上，平均工作时间为8小时，其中43%以上的受访者工作时间超过9小时</p><p style=\"text-align: left;\">　　· 70%受访者认为在工作期间拥有10分钟“自我充电”时间不是一件困难的事情</p><p style=\"text-align: left;\">　　· 60%受访者认为在工作期间有10分钟休息时间足以为自己快速充电</p><p style=\"text-align: left;\">　　临床心理学家黄咏诗女士在发布会上分享为自己快速充电的实用技巧，她表示：“事实上，只要选择正确的休息方法，10分钟也足以为自己充电。以喝咖啡为例，我们可以使用心灵休息法 ── 静观呼吸，慢慢感受咖啡的温度和气味，如果能配合着聆听流水或海洋的声音，能够有效放松大脑及心灵。”</p><p style=\"text-align: left;\">　　这次调查结果反映出沪广深市民的希望在繁忙的工作中适时停下来，抽出10分钟喝杯咖啡、聆听音乐或小睡片刻，为自己充电。金山电池全新推出的“绿再十分充”超快速充电器仅需10分钟就能充好电，喝一杯咖啡的时间既能完成“自我充电”，也满足设备使用的用电需求，为提升工作效率和放松身心注入新能量。</p><p style=\"text-align: left;\">　　<strong>金山电池推出10分钟超快电池充电器*绿再十分充，以创新科技为市场带来革新体验</strong></p><p style=\"text-align: left;\">　　该问卷同时从沪广深市民对循环充电电池的使用方面进行了调查，以了解其对绿色生活方式的态度：</p><p style=\"text-align: left;\">　　· 87%受访者目前没有使用充电电池，其中61%表示会考虑使用充电电池</p><p style=\"text-align: left;\">　　· 58%受访者过往曾使用过充电电池，却只有20%左右市民仍在使用</p><p style=\"text-align: left;\">　　· 60%左右受访者认为充电电池尚未被广泛使用，主要障碍来自于充电时间过长、缺乏相关教育</p><p style=\"text-align: left;\">　　· 90%以上受访者认为充电电池充满电需要1小时或更长的时间</p><p style=\"text-align: left;\">　　金山电池一直致力于为大众提供安全可靠的充电电池，并与消费者的需求和生活方式一起演变及进步。今天，金山电池宣布推出10分钟超快电池充电器*绿再十分充，只需10分钟*即可将4粒绿再十分充充电电池充好电，充电速度比其他品牌提升3倍**。充电器的LED灯可以显示每粒电池的充电状态和模式，并提示用户是否错误插入已损坏电池或一次性电池。尽管其体型小巧，却具备多项创新科技 ，如拥有独特的充电算法以优化充电电流，并能根据各个电池类型、状况和温度用最短的时间为充电电池充好电;绿再十分充内置横流扇，有效防止电池温度过热和提供低噪音的充电环境等。<br></p>',
        11, 4, 1, 0, 1663322665, 1727071154, NULL);
COMMIT;


-- ----------------------------
-- Records of la_article_cate
-- ----------------------------
BEGIN;
INSERT INTO `la_article_cate_{tenantSn}`
VALUES (1, {tenantId}, '科技', 0, 1, 1663317280, 1663317280, NULL),
       (2, {tenantId}, '生活', 0, 1, 1663317280, 1663321464, NULL),
       (3, {tenantId}, '好物', 0, 1, 1727070858, 1727070858, NULL);
COMMIT;


-- ----------------------------
-- Records of la_tenant_pay_config
-- ----------------------------
BEGIN;
INSERT INTO `la_tenant_pay_config_{tenantSn}`
VALUES (1, {tenantId}, '算力支付', 1, '', 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/7ffb69fb589e02d4bf2e153dacd70ddaa958604ccb24a3301a0d88cbd74a9540.png', 128, '算力支付备注');
INSERT INTO `la_tenant_pay_config_{tenantSn}`
VALUES (2, {tenantId}, '微信支付', 2,
        '{\"interface_version\":\"v3\",\"merchant_type\":\"ordinary_merchant\",\"mch_id\":\"\",\"pay_sign_key\":\"\",\"apiclient_cert\":\"\",\"apiclient_key\":\"\"}',
        'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/e235cf1361ec4aad79074c7eabf10f15d6f957a570e0abbb1b4feb98cf9d25ef.png', 123, '微信支付备注');
INSERT INTO `la_tenant_pay_config_{tenantSn}`
VALUES (3, {tenantId}, '支付宝支付', 3,
        '{\"mode\":\"normal_mode\",\"merchant_type\":\"ordinary_merchant\",\"app_id\":\"\",\"private_key\":\"\",\"ali_public_key\":\"\"}',
        'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/68f7359ebbf8f7415f1ce39951dba1fcd7bd60dcce527465b49b3fa6df6b5ea9.png', 123, '支付宝支付');
COMMIT;

-- ----------------------------
-- Records of la_tenant_pay_way
-- ----------------------------

BEGIN;
INSERT INTO `la_tenant_pay_way_{tenantSn}`
VALUES (1, {tenantId}, 1, 1, 0, 1);
INSERT INTO `la_tenant_pay_way_{tenantSn}`
VALUES (2, {tenantId}, 2, 1, 1, 1);
INSERT INTO `la_tenant_pay_way_{tenantSn}`
VALUES (3, {tenantId}, 1, 2, 0, 1);
INSERT INTO `la_tenant_pay_way_{tenantSn}`
VALUES (4, {tenantId}, 2, 2, 1, 1);
INSERT INTO `la_tenant_pay_way_{tenantSn}`
VALUES (5, {tenantId}, 1, 3, 0, 1);
INSERT INTO `la_tenant_pay_way_{tenantSn}`
VALUES (6, {tenantId}, 2, 3, 1, 1);
INSERT INTO `la_tenant_pay_way_{tenantSn}`
VALUES (7, {tenantId}, 3, 3, 0, 1);
INSERT INTO `la_tenant_pay_way_{tenantSn}`
VALUES (8, {tenantId}, 2, 4, 1, 1);
INSERT INTO `la_tenant_pay_way_{tenantSn}`
VALUES (9, {tenantId}, 3, 4, 0, 1);
COMMIT;


-- ----------------------------
-- Records of la_tenant_system_menu_{tenantSn}
-- ----------------------------
BEGIN;
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (4, {tenantId}, 0, 'M', '权限管理', 'el-icon-Lock', 300, '', 'permission', '', '', '', 0, 1, 0, 1656664556, 1710472802);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (5, {tenantId}, 0, 'C', '工作台', 'el-icon-Monitor', 1000, 'workbench/index', 'workbench', 'workbench/index', '', '', 0,
        1, 0, 1656664793, 1664354981);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (6, {tenantId}, 4, 'C', '菜单', 'el-icon-Operation', 100, 'auth.menu/lists', 'menu', 'permission/menu/index', '', '', 1,
        1, 0, 1656664960, 1710472994);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (7, {tenantId}, 4, 'C', '管理员', 'local-icon-shouyiren', 80, 'auth.admin/lists', 'admin', 'permission/admin/index', '',
        '', 0, 1, 0, 1656901567, 1710473013);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (8, {tenantId}, 4, 'C', '角色', 'el-icon-Female', 90, 'auth.role/lists', 'role', 'permission/role/index', '', '', 0, 1, 0,
        1656901660, 1710473000);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (12, {tenantId}, 8, 'A', '新增', '', 1, 'auth.role/add', '', '', '', '', 0, 1, 0, 1657001790, 1663750625);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (14, {tenantId}, 8, 'A', '编辑', '', 1, 'auth.role/edit', '', '', '', '', 0, 1, 0, 1657001924, 1663750631);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (15, {tenantId}, 8, 'A', '删除', '', 1, 'auth.role/delete', '', '', '', '', 0, 1, 0, 1657001982, 1663750637);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (16, {tenantId}, 6, 'A', '新增', '', 1, 'auth.menu/add', '', '', '', '', 0, 1, 0, 1657072523, 1663750565);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (17, {tenantId}, 6, 'A', '编辑', '', 1, 'auth.menu/edit', '', '', '', '', 0, 1, 0, 1657073955, 1663750570);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (18, {tenantId}, 6, 'A', '删除', '', 1, 'auth.menu/delete', '', '', '', '', 0, 1, 0, 1657073987, 1663750578);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (19, {tenantId}, 7, 'A', '新增', '', 1, 'auth.admin/add', '', '', '', '', 0, 1, 0, 1657074035, 1663750596);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (20, {tenantId}, 7, 'A', '编辑', '', 1, 'auth.admin/edit', '', '', '', '', 0, 1, 0, 1657074071, 1663750603);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (21, {tenantId}, 7, 'A', '删除', '', 1, 'auth.admin/delete', '', '', '', '', 0, 1, 0, 1657074108, 1663750609);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (25, {tenantId}, 0, 'M', '组织管理', 'el-icon-OfficeBuilding', 400, '', 'organization', '', '', '', 0, 1, 0, 1657099914,
        1710472797);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (26, {tenantId}, 25, 'C', '部门管理', 'el-icon-Coordinate', 100, 'dept.dept/lists', 'department',
        'organization/department/index', '', '', 1, 1, 0, 1657099989, 1710472962);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (27, {tenantId}, 25, 'C', '岗位管理', 'el-icon-PriceTag', 90, 'dept.jobs/lists', 'post', 'organization/post/index', '',
        '', 0, 1, 0, 1657100044, 1710472967);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (28, {tenantId}, 0, 'M', '系统设置', 'el-icon-Setting', 200, '', 'setting', '', '', '', 0, 1, 0, 1657100164, 1710472807);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (29, {tenantId}, 28, 'M', '网站设置', 'el-icon-Basketball', 100, '', 'website', '', '', '', 0, 1, 0, 1657100230,
        1710473049);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (30, {tenantId}, 29, 'C', '网站信息', '', 1, 'setting.web.web_setting/getWebsite', 'information',
        'setting/website/information', '', '', 0, 1, 0, 1657100306, 1657164412);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (31, {tenantId}, 29, 'C', '网站备案', '', 1, 'setting.web.web_setting/getCopyright', 'filing', 'setting/website/filing',
        '', '', 0, 1, 0, 1657100434, 1657164723);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (32, {tenantId}, 29, 'C', '政策协议', '', 1, 'setting.web.web_setting/getAgreement', 'protocol',
        'setting/website/protocol', '', '', 0, 1, 0, 1657100571, 1657164770);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (35, {tenantId}, 28, 'M', '系统维护', 'el-icon-SetUp', 50, '', 'system', '', '', '', 0, 1, 0, 1657161569, 1710473122);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (37, {tenantId}, 35, 'C', '系统缓存', '', 80, '', 'cache', 'setting/system/cache', '', '', 0, 1, 0, 1657161896,
        1710473258);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (45, {tenantId}, 26, 'A', '新增', '', 1, 'dept.dept/add', '', '', '', '', 0, 1, 0, 1657163548, 1663750492);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (46, {tenantId}, 26, 'A', '编辑', '', 1, 'dept.dept/edit', '', '', '', '', 0, 1, 0, 1657163599, 1663750498);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (47, {tenantId}, 26, 'A', '删除', '', 1, 'dept.dept/delete', '', '', '', '', 0, 1, 0, 1657163687, 1663750504);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (48, {tenantId}, 27, 'A', '新增', '', 1, 'dept.jobs/add', '', '', '', '', 0, 1, 0, 1657163778, 1663750524);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (49, {tenantId}, 27, 'A', '编辑', '', 1, 'dept.jobs/edit', '', '', '', '', 0, 1, 0, 1657163800, 1663750530);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (50, {tenantId}, 27, 'A', '删除', '', 1, 'dept.jobs/delete', '', '', '', '', 0, 1, 0, 1657163820, 1663750535);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (51, {tenantId}, 30, 'A', '保存', '', 1, 'setting.web.web_setting/setWebsite', '', '', '', '', 0, 1, 0, 1657164469,
        1663750649);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (52, {tenantId}, 31, 'A', '保存', '', 1, 'setting.web.web_setting/setCopyright', '', '', '', '', 0, 1, 0, 1657164692,
        1663750657);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (53, {tenantId}, 32, 'A', '保存', '', 1, 'setting.web.web_setting/setAgreement', '', '', '', '', 0, 1, 0, 1657164824,
        1663750665);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (54, {tenantId}, 28, 'C', '存储设置', 'el-icon-FolderOpened', 70, 'setting.storage/lists', 'storage',
        'setting/storage/index', '', '', 0, 1, 0, 1657165303, 1663750673);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (55, {tenantId}, 54, 'A', '设置', '', 1, 'setting.storage/setup', '', '', '', '', 0, 1, 0, 1657165303,
        1663750673);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (56, {tenantId}, 54, 'A', '切换', '', 1, 'setting.storage/change', '', '', '', '', 0, 1, 0, 1657165303,
        1663750673);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (57, {tenantId}, 54, 'A', '详情', '', 1, 'setting.storage/detail', '', '', '', '', 0, 1, 0, 1657165303,
        1663750673);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (61, {tenantId}, 37, 'A', '清除系统缓存', '', 1, 'setting.system.cache/clear', '', '', '', '', 0, 1, 0, 1657173837,
        1657173939);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (63, {tenantId}, 158, 'M', '素材管理', 'el-icon-Picture', 0, '', 'material', '', '', '', 0, 1, 0, 1657507133, 1710472243);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (64, {tenantId}, 63, 'C', '素材中心', 'el-icon-PictureRounded', 0, '', 'index', 'material/index', '', '', 0, 1, 0,
        1657507296, 1664355653);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (66, {tenantId}, 26, 'A', '详情', '', 0, 'dept.dept/detail', '', '', '', '', 0, 1, 0, 1663725459, 1663750516);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (67, {tenantId}, 27, 'A', '详情', '', 0, 'dept.jobs/detail', '', '', '', '', 0, 1, 0, 1663725514, 1663750559);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (68, {tenantId}, 6, 'A', '详情', '', 0, 'auth.menu/detail', '', '', '', '', 0, 1, 0, 1663725564, 1663750584);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (69, {tenantId}, 7, 'A', '详情', '', 0, 'auth.admin/detail', '', '', '', '', 0, 1, 0, 1663725623, 1663750615);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (70, {tenantId}, 158, 'M', '文章资讯', 'el-icon-ChatLineSquare', 90, '', 'article', '', '', '', 0, 1, 0, 1663749965,
        1710471867);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (71, {tenantId}, 70, 'C', '文章管理', 'el-icon-ChatDotSquare', 0, 'article.article/lists', 'lists', 'article/lists/index',
        '', '', 0, 1, 0, 1663750101, 1664354615);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (72, {tenantId}, 70, 'C', '文章添加/编辑', '', 0, 'article.article/add:edit', 'lists/edit', 'article/lists/edit',
        '/article/lists', '', 0, 0, 0, 1663750153, 1664356275);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (73, {tenantId}, 70, 'C', '文章栏目', 'el-icon-CollectionTag', 0, 'article.articleCate/lists', 'column',
        'article/column/index', '', '', 1, 1, 0, 1663750287, 1664354678);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (74, {tenantId}, 71, 'A', '新增', '', 0, 'article.article/add', '', '', '', '', 0, 1, 0, 1663750335, 1663750335);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (75, {tenantId}, 71, 'A', '详情', '', 0, 'article.article/detail', '', '', '', '', 0, 1, 0, 1663750354, 1663750383);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (76, {tenantId}, 71, 'A', '删除', '', 0, 'article.article/delete', '', '', '', '', 0, 1, 0, 1663750413, 1663750413);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (77, {tenantId}, 71, 'A', '修改状态', '', 0, 'article.article/updateStatus', '', '', '', '', 0, 1, 0, 1663750442,
        1663750442);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (78, {tenantId}, 73, 'A', '添加', '', 0, 'article.articleCate/add', '', '', '', '', 0, 1, 0, 1663750483, 1663750483);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (79, {tenantId}, 73, 'A', '删除', '', 0, 'article.articleCate/delete', '', '', '', '', 0, 1, 0, 1663750895, 1663750895);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (80, {tenantId}, 73, 'A', '详情', '', 0, 'article.articleCate/detail', '', '', '', '', 0, 1, 0, 1663750913, 1663750913);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (81, {tenantId}, 73, 'A', '修改状态', '', 0, 'article.articleCate/updateStatus', '', '', '', '', 0, 1, 0, 1663750936,
        1663750936);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (82, {tenantId}, 0, 'M', '渠道设置', 'el-icon-Message', 500, '', 'channel', '', '', '', 0, 1, 0, 1663754084, 1710472649);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (83, {tenantId}, 82, 'C', 'h5设置', 'el-icon-Cellphone', 100, 'channel.web_page_setting/getConfig', 'h5', 'channel/h5',
        '', '', 0, 1, 0, 1663754158, 1710472929);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (84, {tenantId}, 83, 'A', '保存', '', 0, 'channel.web_page_setting/setConfig', '', '', '', '', 0, 1, 0, 1663754259,
        1663754259);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (85, {tenantId}, 82, 'M', '微信公众号', 'local-icon-dingdan', 80, '', 'wx_oa', '', '', '', 0, 1, 0, 1663755470,
        1710472946);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (86, {tenantId}, 85, 'C', '公众号配置', '', 0, 'channel.official_account_setting/getConfig', 'config',
        'channel/wx_oa/config', '', '', 0, 1, 0, 1663755663, 1664355450);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (87, {tenantId}, 85, 'C', '菜单管理', '', 0, 'channel.official_account_menu/detail', 'menu', 'channel/wx_oa/menu', '', '',
        0, 1, 0, 1663755767, 1664355456);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (88, {tenantId}, 86, 'A', '保存', '', 0, 'channel.official_account_setting/setConfig', '', '', '', '', 0, 1, 0,
        1663755799, 1663755799);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (89, {tenantId}, 86, 'A', '保存并发布', '', 0, 'channel.official_account_menu/save', '', '', '', '', 0, 1, 0, 1663756490,
        1663756490);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (90, {tenantId}, 85, 'C', '关注回复', '', 0, 'channel.official_account_reply/lists', 'follow',
        'channel/wx_oa/reply/follow_reply', '', '', 0, 1, 0, 1663818358, 1663818366);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (91, {tenantId}, 85, 'C', '关键字回复', '', 0, '', 'keyword', 'channel/wx_oa/reply/keyword_reply', '', '', 0, 1, 0,
        1663818445, 1663818445);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (93, {tenantId}, 85, 'C', '默认回复', '', 0, '', 'default', 'channel/wx_oa/reply/default_reply', '', '', 0, 1, 0,
        1663818580, 1663818580);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (94, {tenantId}, 82, 'C', '微信小程序', 'local-icon-weixin', 90, 'channel.mnp_settings/getConfig', 'weapp',
        'channel/weapp', '', '', 0, 1, 0, 1663831396, 1710472941);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (95, {tenantId}, 94, 'A', '保存', '', 0, 'channel.mnp_settings/setConfig', '', '', '', '', 0, 1, 0, 1663831436,
        1663831436);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (96, {tenantId}, 0, 'M', '装修管理', 'el-icon-Brush', 600, '', 'decoration', '', '', '', 0, 1, 0, 1663834825, 1710472099);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (97, {tenantId}, 175, 'C', '页面装修', 'el-icon-CopyDocument', 100, 'decorate.page/detail', 'pages',
        'decoration/pages/index', '', '', 0, 1, 0, 1663834879, 1710929256);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (98, {tenantId}, 97, 'A', '保存', '', 0, 'decorate.page/save', '', '', '', '', 0, 1, 0, 1663834956, 1663834956);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (99, {tenantId}, 175, 'C', '底部导航', 'el-icon-Position', 90, 'decorate.tabbar/detail', 'tabbar', 'decoration/tabbar',
        '', '', 0, 1, 0, 1663835004, 1710929262);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (100, {tenantId}, 99, 'A', '保存', '', 0, 'decorate.tabbar/save', '', '', '', '', 0, 1, 0, 1663835018, 1663835018);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (101, {tenantId}, 158, 'M', '消息管理', 'el-icon-ChatDotRound', 80, '', 'message', '', '', '', 0, 1, 0, 1663838602,
        1710471874);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (102, {tenantId}, 101, 'C', '通知设置', '', 0, 'notice.notice/settingLists', 'notice', 'message/notice/index', '', '', 0,
        1, 0, 1663839195, 1663839195);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (103, {tenantId}, 102, 'A', '详情', '', 0, 'notice.notice/detail', '', '', '', '', 0, 1, 0, 1663839537, 1663839537);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (104, {tenantId}, 101, 'C', '通知设置编辑', '', 0, 'notice.notice/set', 'notice/edit', 'message/notice/edit',
        '/message/notice', '', 0, 0, 0, 1663839873, 1663898477);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (105, {tenantId}, 71, 'A', '编辑', '', 0, 'article.article/edit', '', '', '', '', 0, 1, 0, 1663840043, 1663840053);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (107, {tenantId}, 101, 'C', '短信设置', '', 0, 'notice.sms_config/getConfig', 'short_letter',
        'message/short_letter/index', '', '', 0, 1, 0, 1663898591, 1664355708);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (108, {tenantId}, 107, 'A', '设置', '', 0, 'notice.sms_config/setConfig', '', '', '', '', 0, 1, 0, 1663898644,
        1663898644);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (109, {tenantId}, 107, 'A', '详情', '', 0, 'notice.sms_config/detail', '', '', '', '', 0, 1, 0, 1663898661, 1663898661);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (110, {tenantId}, 28, 'C', '热门搜索', 'el-icon-Search', 60, 'setting.hot_search/getConfig', 'search',
        'setting/search/index', '', '', 0, 1, 0, 1663901821, 1710473109);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (111, {tenantId}, 110, 'A', '保存', '', 0, 'setting.hot_search/setConfig', '', '', '', '', 0, 1, 0, 1663901856,
        1663901856);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (112, {tenantId}, 28, 'M', '用户设置', 'local-icon-keziyuyue', 90, '', 'user', '', '', '', 0, 1, 0, 1663903302,
        1710473056);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (113, {tenantId}, 112, 'C', '用户设置', '', 0, 'setting.user.user/getConfig', 'setup', 'setting/user/setup', '', '', 0, 1,
        0, 1663903506, 1663903506);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (114, {tenantId}, 113, 'A', '保存', '', 0, 'setting.user.user/setConfig', '', '', '', '', 0, 1, 0, 1663903522,
        1663903522);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (115, {tenantId}, 112, 'C', '登录注册', '', 0, 'setting.user.user/getRegisterConfig', 'login_register',
        'setting/user/login_register', '', '', 0, 1, 0, 1663903832, 1663903832);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (116, {tenantId}, 115, 'A', '保存', '', 0, 'setting.user.user/setRegisterConfig', '', '', '', '', 0, 1, 0, 1663903852,
        1663903852);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (117, {tenantId}, 0, 'M', '用户管理', 'el-icon-User', 900, '', 'consumer', '', '', '', 0, 1, 0, 1663904351, 1710472074);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (118, {tenantId}, 117, 'C', '用户列表', 'local-icon-user_guanli', 100, 'user.user/lists', 'lists', 'consumer/lists/index',
        '', '', 0, 1, 0, 1663904392, 1710471845);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (119, {tenantId}, 117, 'C', '用户详情', '', 90, 'user.user/detail', 'lists/detail', 'consumer/lists/detail',
        '/consumer/lists', '', 0, 0, 0, 1663904470, 1710471851);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (120, {tenantId}, 119, 'A', '编辑', '', 0, 'user.user/edit', '', '', '', '', 0, 1, 0, 1663904499, 1663904499);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (9016, {tenantId}, 117, 'C', '应用任务', 'el-icon-List', 90, 'ai_task/lists', 'task', 'consumer/task/index',
        '', '', 0, 1, 0, 1727700000, 1727700000);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (9017, {tenantId}, 9016, 'A', '详情', '', 1, 'ai_task/detail', '', '', '', '', 0, 1, 0, 1727700000,
        1727700000);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (9018, {tenantId}, 9016, 'A', '查询', '', 2, 'ai_task/query', '', '', '', '', 0, 1, 0, 1727700000,
        1727700000);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (140, {tenantId}, 82, 'C', '微信配置', 'local-icon-notice_buyer', 70, 'channel.open_setting/getConfig',
        'open_setting', 'channel/open_setting', '', '', 0, 1, 0, 1666085713, 1710472951);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (141, {tenantId}, 140, 'A', '保存', '', 0, 'channel.open_setting/setConfig', '', '', '', '', 0, 1, 0, 1666085751,
        1666085776);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (142, {tenantId}, 176, 'C', 'PC端装修', 'el-icon-Monitor', 8, '', 'pc', 'decoration/pc', '', '', 0, 0, 0, 1668423284,
        1710901602);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (148, {tenantId}, 0, 'M', '模板示例', 'el-icon-SetUp', 100, '', 'template', '', '', '', 0, 1, 0, 1670206819, 1710472811);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (149, {tenantId}, 148, 'M', '组件示例', 'el-icon-Coin', 0, '', 'component', '', '', '', 0, 1, 0, 1670207182, 1670207244);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (150, {tenantId}, 149, 'C', '富文本', '', 90, '', 'rich_text', 'template/component/rich_text', '', '', 0, 1, 0,
        1670207751, 1710473315);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (151, {tenantId}, 149, 'C', '上传文件', '', 80, '', 'upload', 'template/component/upload', '', '', 0, 1, 0, 1670208925,
        1710473322);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (152, {tenantId}, 149, 'C', '图标', '', 100, '', 'icon', 'template/component/icon', '', '', 0, 1, 0, 1670230069,
        1710473306);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (153, {tenantId}, 149, 'C', '文件选择器', '', 60, '', 'file', 'template/component/file', '', '', 0, 1, 0, 1670232129,
        1710473341);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (154, {tenantId}, 149, 'C', '链接选择器', '', 50, '', 'link', 'template/component/link', '', '', 0, 1, 0, 1670292636,
        1710473346);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (155, {tenantId}, 149, 'C', '超出自动打点', '', 40, '', 'overflow', 'template/component/overflow', '', '', 0, 1, 0,
        1670292883, 1710473351);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (156, {tenantId}, 149, 'C', '悬浮input', '', 70, '', 'popover_input', 'template/component/popover_input', '', '', 0, 1, 0,
        1670293336, 1710473329);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (157, {tenantId}, 119, 'A', '算力调整', '', 0, 'user.user/adjustMoney', '', '', '', '', 0, 1, 0, 1677143088, 1677143088);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (158, {tenantId}, 0, 'M', '应用管理', 'el-icon-Postcard', 800, '', 'app', '', '', '', 0, 1, 0, 1677143430, 1710472079);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (159, {tenantId}, 166, 'C', '用户充值', 'local-icon-fukuan', 80, 'recharge.recharge/getConfig', 'recharge',
        'app/recharge/index', '', '', 0, 1, 0, 1677144284, 1710471860);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (160, {tenantId}, 159, 'A', '保存', '', 0, 'recharge.recharge/setConfig', '', '', '', '', 0, 1, 0, 1677145012,
        1677145012);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (161, {tenantId}, 28, 'M', '支付设置', 'local-icon-set_pay', 80, '', 'pay', '', '', '', 0, 1, 0, 1677148075, 1710473061);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (162, {tenantId}, 161, 'C', '支付方式', '', 0, 'setting.pay.pay_way/getPayWay', 'method', 'setting/pay/method/index', '',
        '', 0, 1, 0, 1677148207, 1677148207);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (163, {tenantId}, 161, 'C', '支付配置', '', 0, 'setting.pay.pay_config/lists', 'config', 'setting/pay/config/index', '',
        '', 0, 1, 0, 1677148260, 1677148374);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (164, {tenantId}, 162, 'A', '设置支付方式', '', 0, 'setting.pay.pay_way/setPayWay', '', '', '', '', 0, 1, 0, 1677219624,
        1677219624);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (165, {tenantId}, 163, 'A', '配置', '', 0, 'setting.pay.pay_config/setConfig', '', '', '', '', 0, 1, 0, 1677219655,
        1677219655);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (166, {tenantId}, 0, 'M', '财务管理', 'local-icon-user_gaikuang', 700, '', 'finance', '', '', '', 0, 1, 0, 1677552269,
        1710472085);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (167, {tenantId}, 166, 'C', '充值记录', 'el-icon-Wallet', 90, 'recharge.recharge/lists', 'recharge_record',
        'finance/recharge_record', '', '', 0, 1, 0, 1677552757, 1710472902);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (168, {tenantId}, 166, 'C', '算力明细', 'local-icon-qianbao', 100, 'finance.account_log/lists', 'balance_details',
        'finance/balance_details', '', '', 0, 1, 0, 1677552976, 1710472894);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (169, {tenantId}, 167, 'A', '退款', '', 0, 'recharge.recharge/refund', '', '', '', '', 0, 1, 0, 1677809715, 1677809715);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (170, {tenantId}, 166, 'C', '退款记录', 'local-icon-heshoujilu', 0, 'finance.refund/record', 'refund_record',
        'finance/refund_record', '', '', 0, 1, 0, 1677811271, 1677811271);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (171, {tenantId}, 170, 'A', '重新退款', '', 0, 'recharge.recharge/refundAgain', '', '', '', '', 0, 1, 0, 1677811295,
        1677811295);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (172, {tenantId}, 170, 'A', '退款日志', '', 0, 'finance.refund/log', '', '', '', '', 0, 1, 0, 1677811361, 1677811361);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (173, {tenantId}, 175, 'C', '系统风格', 'el-icon-Brush', 80, '', 'style', 'decoration/style/style', '', '', 0, 1, 0,
        1681635044, 1710929278);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (175, {tenantId}, 96, 'M', '移动端', '', 100, '', 'mobile', '', '', '', 0, 1, 0, 1710901543, 1710929294);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (176, {tenantId}, 96, 'M', 'PC端', '', 90, '', 'pc', '', '', '', 0, 1, 0, 1710901592, 1710929299);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (177, {tenantId},29, 'C', '站点统计', '', 0, 'setting.web.web_setting/getSiteStatistics', 'statistics', 'setting/website/statistics', '', '', 0, 1, 0, 1726841481, 1726843434);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (178, {tenantId},177, 'A', '保存', '', 0, 'setting.web.web_setting/saveSiteStatistics', '', '', '', '', 1, 1, 0, 1726841507, 1726841507);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`app_code`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`)
VALUES (193, {tenantId},29, 'C', '网站轮播', '', 2, 'setting.web.web_banner/lists', 'banner', 'setting/website/banner', '', '', 0, 1, 0, '', 'core', 'core_tenant_website_banner', 1, UNIX_TIMESTAMP(), UNIX_TIMESTAMP());
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`app_code`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`)
VALUES
(194, {tenantId},193, 'A', '保存', '', 0, 'setting.web.web_banner/save', '', '', '', '', 0, 1, 0, '', 'core', 'core_tenant_website_banner_save', 1, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()),
(195, {tenantId},193, 'A', '删除', '', 0, 'setting.web.web_banner/delete', '', '', '', '', 0, 1, 0, '', 'core', 'core_tenant_website_banner_delete', 1, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()),
(196, {tenantId},193, 'A', '状态', '', 0, 'setting.web.web_banner/status', '', '', '', '', 0, 1, 0, '', 'core', 'core_tenant_website_banner_status', 1, UNIX_TIMESTAMP(), UNIX_TIMESTAMP());
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (179, {tenantId}, 166, 'M', '套餐管理', 'el-icon-Tickets', 110, '', 'package', '', '', '', 0, 1, 0, 1778000000, 1778000000);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (180, {tenantId}, 188, 'A', '新增', '', 0, 'finance.membership_plan/add', '', '', '', '', 0, 1, 0, 1778000000, 1778000000);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (181, {tenantId}, 188, 'A', '编辑', '', 0, 'finance.membership_plan/edit', '', '', '', '', 0, 1, 0, 1778000000, 1778000000);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (182, {tenantId}, 188, 'A', '删除', '', 0, 'finance.membership_plan/delete', '', '', '', '', 0, 1, 0, 1778000000, 1778000000);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (183, {tenantId}, 188, 'A', '详情', '', 0, 'finance.membership_plan/detail', '', '', '', '', 0, 1, 0, 1778000000, 1778000000);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (184, {tenantId}, 188, 'A', '可关联应用', '', 0, 'finance.membership_plan/apps', '', '', '', '', 0, 1, 0, 1778000000, 1778000000);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (185, {tenantId}, 166, 'C', '订单管理', 'el-icon-Document', 105, 'finance.membership_order/lists', 'membership_order',
        'finance/membership_order', '', '', 0, 1, 0, 1778000000, 1778000000);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (186, {tenantId}, 185, 'A', '详情', '', 0, 'finance.membership_order/detail', '', '', '', '', 0, 1, 0, 1778000000, 1778000000);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (187, {tenantId}, 179, 'C', '算力套餐', 'el-icon-Coin', 100, 'finance.recharge_package/lists', 'recharge_package',
        'finance/recharge_package', '', '', 0, 1, 0, 1778000000, 1778000000);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (188, {tenantId}, 179, 'C', '会员套餐', 'el-icon-Medal', 90, 'finance.membership_plan/lists', 'membership_plan',
        'finance/membership_plan', '', '', 0, 1, 0, 1778000000, 1778000000);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (189, {tenantId}, 187, 'A', '新增', '', 0, 'finance.recharge_package/add', '', '', '', '', 0, 1, 0, 1778000000, 1778000000);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (190, {tenantId}, 187, 'A', '编辑', '', 0, 'finance.recharge_package/edit', '', '', '', '', 0, 1, 0, 1778000000, 1778000000);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (191, {tenantId}, 187, 'A', '删除', '', 0, 'finance.recharge_package/delete', '', '', '', '', 0, 1, 0, 1778000000, 1778000000);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
VALUES (192, {tenantId}, 187, 'A', '详情', '', 0, 'finance.recharge_package/detail', '', '', '', '', 0, 1, 0, 1778000000, 1778000000);

INSERT INTO `la_tenant_system_menu_{tenantSn}` (`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`app_code`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`)
VALUES ({tenantId},0,'M','算力商城','el-icon-Goods',70,'','power-mall','','','',0,1,0,'','core','core_tenant_power_mall',1,1782604800,1782604800);
SET @core_tenant_power_mall_id := LAST_INSERT_ID();
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`app_code`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`)
VALUES
({tenantId},@core_tenant_power_mall_id,'C','购买算力','el-icon-Coin',100,'power.mall/packages','buy','power_mall/index','','',0,1,0,'','core','core_tenant_power_mall_buy',1,1782604800,1782604800),
({tenantId},@core_tenant_power_mall_id,'C','购买记录','el-icon-Document',90,'power.mall/orders','records','power_mall/records','','',0,1,0,'','core','core_tenant_power_mall_records',1,1782604800,1782604800),
({tenantId},@core_tenant_power_mall_id,'C','点数流水','el-icon-Notebook',80,'power.mall/consumeLogs','consume-logs','power_mall/consume_logs','','',0,1,0,'','core','core_tenant_power_mall_consume_logs',1,1782604800,1782604800),
({tenantId},@core_tenant_power_mall_id,'C','算力市场','el-icon-Connection',110,'power.market/models','market','power_mall/market','','',0,1,0,'','core','core_tenant_power_market',1,1782604800,1782604800);
SET @core_tenant_power_market_id := (
  SELECT `id` FROM `la_tenant_system_menu_{tenantSn}`
  WHERE `tenant_id` = {tenantId} AND `source_menu_key` = 'core_tenant_power_market'
  ORDER BY `id` DESC
  LIMIT 1
);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`app_code`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`)
VALUES ({tenantId},0,'M','任务日志','el-icon-Document',50,'','task-log','','','',0,1,0,'','core','core_task_log_tenant',1,1782691200,1782691200);
SET @core_tenant_task_log_id := LAST_INSERT_ID();
UPDATE `la_tenant_system_menu_{tenantSn}`
SET `pid`=@core_tenant_task_log_id,`name`='应用日志',`sort`=100,`perms`='ai_task/lists',`paths`='application',`component`='consumer/task/index',`update_time`=1782691200
WHERE `tenant_id`={tenantId} AND `source_menu_key`='core_ai_task_tenant';
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`app_code`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`)
VALUES ({tenantId},@core_tenant_task_log_id,'C','消耗日志','el-icon-DataAnalysis',70,'ai_consumption/lists','consumption','power_mall/consumption','','',0,1,0,'','core','core_ai_consumption_tenant',1,1782691200,1782691200);
SET @core_tenant_ai_consumption_id := LAST_INSERT_ID();
SET @core_tenant_power_buy_id := (
  SELECT `id` FROM `la_tenant_system_menu_{tenantSn}`
  WHERE `tenant_id` = {tenantId} AND `source_menu_key` = 'core_tenant_power_mall_buy'
  ORDER BY `id` DESC
  LIMIT 1
);
SET @core_tenant_power_records_id := (
  SELECT `id` FROM `la_tenant_system_menu_{tenantSn}`
  WHERE `tenant_id` = {tenantId} AND `source_menu_key` = 'core_tenant_power_mall_records'
  ORDER BY `id` DESC
  LIMIT 1
);
SET @core_tenant_power_consume_logs_id := (
  SELECT `id` FROM `la_tenant_system_menu_{tenantSn}`
  WHERE `tenant_id` = {tenantId} AND `source_menu_key` = 'core_tenant_power_mall_consume_logs'
  ORDER BY `id` DESC
  LIMIT 1
);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`app_code`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`)
VALUES
({tenantId},@core_tenant_power_buy_id,'A','算力概览','',0,'power.mall/stats','','','','',0,0,0,'','core','core_tenant_power_mall_stats',1,1782604800,1782604800),
({tenantId},@core_tenant_power_buy_id,'A','创建订单','',0,'power.mall/createOrder','','','','',0,0,0,'','core','core_tenant_power_mall_create_order',1,1782604800,1782604800),
({tenantId},@core_tenant_power_buy_id,'A','支付方式','',0,'power.pay/payWay','','','','',0,0,0,'','core','core_tenant_power_pay_way',1,1782604800,1782604800),
({tenantId},@core_tenant_power_buy_id,'A','预支付','',0,'power.pay/prepay','','','','',0,0,0,'','core','core_tenant_power_pay_prepay',1,1782604800,1782604800),
({tenantId},@core_tenant_power_buy_id,'A','支付状态','',0,'power.pay/payStatus','','','','',0,0,0,'','core','core_tenant_power_pay_status',1,1782604800,1782604800),
({tenantId},@core_tenant_power_records_id,'A','订单详情','',0,'power.mall/orderDetail','','','','',0,0,0,'','core','core_tenant_power_mall_order_detail',1,1782604800,1782604800),
({tenantId},@core_tenant_power_consume_logs_id,'A','消耗详情','',0,'power.mall/consumeLogDetail','','','','',0,0,0,'','core','core_tenant_power_mall_consume_log_detail',1,1782604800,1782604800),
({tenantId},@core_tenant_power_market_id,'A','模型列表','',0,'power.market/models','','','','',0,0,0,'','core','core_tenant_power_market_models',1,1782604800,1782604800),
({tenantId},@core_tenant_power_market_id,'A','详情','',0,'power.market/detail','','','','',0,0,0,'','core','core_tenant_power_market_detail',1,1782604800,1782604800),
({tenantId},@core_tenant_power_market_id,'A','应用列表','',0,'power.market/apps','','','','',0,0,0,'','core','core_tenant_power_market_apps',1,1782604800,1782604800),
({tenantId},@core_tenant_power_market_id,'A','应用详情','',0,'power.market/appDetail','','','','',0,0,0,'','core','core_tenant_power_market_app_detail',1,1782604800,1782604800),
({tenantId},@core_tenant_power_market_id,'A','保存配置','',0,'power.market/savePrices','','','','',0,0,0,'','core','core_tenant_power_market_save_prices',1,1782604800,1782604800),
({tenantId},@core_tenant_power_market_id,'A','批量上架','',0,'power.market/batchShelf','','','','',0,0,0,'','core','core_tenant_power_market_batch_shelf',1,1782604800,1782604800),
({tenantId},@core_tenant_power_market_id,'A','保存展示','',0,'power.market/saveDisplay','','','','',0,0,0,'','core','core_tenant_power_market_save_display',1,1782604800,1782604800);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`app_code`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`)
VALUES ({tenantId},@core_tenant_ai_consumption_id,'A','详情','',0,'ai_consumption/detail','','','','',0,0,0,'','core','core_ai_consumption_tenant_detail',1,1782691200,1782691200);

UPDATE `la_tenant_system_menu_{tenantSn}`
SET `app_code` = '', `source` = 'core', `source_menu_key` = 'core_tenant_message', `is_core` = 1, `update_time` = 1782691200
WHERE `tenant_id` = {tenantId}
  AND `source` = 'core'
  AND `source_menu_key` = ''
  AND `name` = '消息管理'
  AND `paths` = 'message';

DELETE FROM `la_membership_plan_app`
WHERE `tenant_id` = {tenantId}
  AND `app_code` IN ('aigc_image', 'aigc_video', 'aigc_digital_human', 'aigc_canvas', 'aigc_llm', 'aigc_hairstyle', 'aigc_fitting', 'aigc_product_image', 'aigc_style_transfer', 'aigc_photo_restore', 'aigc_model_wear', 'aigc_background_removal', 'aigc_image_translate', 'aigc_one_click_cleanup', 'aigc_product_suite', 'aigc_product_multi_angle', 'aigc_fashion_lookbook', 'aigc_product_promo_video', 'aigc_action_transfer', 'aigc_person_replacement', 'aigc_outpaint', 'aigc_local_redraw', 'aigc_short_drama');

INSERT INTO `la_membership_plan` (
  `tenant_id`,
  `name`,
  `description`,
  `monthly_price`,
  `yearly_price`,
  `monthly_market_price`,
  `yearly_market_price`,
  `monthly_bonus_points`,
  `yearly_bonus_points`,
  `features`,
  `is_recommend`,
  `status`,
  `sort`,
  `create_time`,
  `update_time`
)
SELECT
  {tenantId},
  '免费会员',
  '系统默认免费会员，默认AIGC应用可直接使用',
  0.00,
  0.00,
  0.00,
  0.00,
  0.00,
  0.00,
  '["默认AIGC应用永久免费使用","可购买算力继续创作","会员权益可由租户继续调整"]',
  0,
  1,
  100,
  UNIX_TIMESTAMP(),
  UNIX_TIMESTAMP()
WHERE NOT EXISTS (
  SELECT 1 FROM `la_membership_plan`
  WHERE `tenant_id` = {tenantId} AND `name` = '免费会员'
);

INSERT INTO `la_membership_plan` (
  `tenant_id`,
  `name`,
  `description`,
  `monthly_price`,
  `yearly_price`,
  `monthly_market_price`,
  `yearly_market_price`,
  `monthly_bonus_points`,
  `yearly_bonus_points`,
  `features`,
  `is_recommend`,
  `status`,
  `sort`,
  `create_time`,
  `update_time`
)
SELECT
  {tenantId},
  plans.`name`,
  plans.`description`,
  plans.`monthly_price`,
  plans.`yearly_price`,
  plans.`monthly_market_price`,
  plans.`yearly_market_price`,
  plans.`monthly_bonus_points`,
  plans.`yearly_bonus_points`,
  plans.`features`,
  plans.`is_recommend`,
  1,
  plans.`sort`,
  UNIX_TIMESTAMP(),
  UNIX_TIMESTAMP()
FROM (
  SELECT '基础会员' AS `name`, '适合轻量创作用户，赠送基础算力' AS `description`, 19.90 AS `monthly_price`, 199.00 AS `yearly_price`, 29.90 AS `monthly_market_price`, 299.00 AS `yearly_market_price`, 100.00 AS `monthly_bonus_points`, 1500.00 AS `yearly_bonus_points`, '["每月赠送100算力","按年开通赠送1500算力","适合个人轻量创作"]' AS `features`, 0 AS `is_recommend`, 90 AS `sort`
  UNION ALL
  SELECT '高级会员', '适合高频创作用户，赠送更多算力', 39.90, 399.00, 69.90, 699.00, 300.00, 4200.00, '["每月赠送300算力","按年开通赠送4200算力","适合高频图文与视频创作"]', 1, 80
) plans
WHERE NOT EXISTS (
  SELECT 1 FROM `la_membership_plan`
  WHERE `tenant_id` = {tenantId} AND `name` = plans.`name`
);

INSERT INTO `la_recharge_package` (
  `tenant_id`,
  `name`,
  `points`,
  `amount`,
  `market_amount`,
  `is_recommend`,
  `status`,
  `sort`,
  `create_time`,
  `update_time`
)
SELECT
  {tenantId},
  packages.`name`,
  packages.`points`,
  packages.`amount`,
  packages.`market_amount`,
  packages.`is_recommend`,
  1,
  packages.`sort`,
  UNIX_TIMESTAMP(),
  UNIX_TIMESTAMP()
FROM (
  SELECT '体验包' AS `name`, 10.00 AS `points`, 10.00 AS `amount`, 0.00 AS `market_amount`, 0 AS `is_recommend`, 100 AS `sort`
  UNION ALL
  SELECT '轻量包', 30.00, 30.00, 0.00, 0, 90
  UNION ALL
  SELECT '标准包', 50.00, 50.00, 0.00, 0, 80
  UNION ALL
  SELECT '进阶包', 100.00, 100.00, 0.00, 1, 70
  UNION ALL
  SELECT '专业包', 300.00, 300.00, 0.00, 0, 60
  UNION ALL
  SELECT '团队包', 500.00, 500.00, 0.00, 0, 50
) packages
WHERE NOT EXISTS (
  SELECT 1 FROM `la_recharge_package`
  WHERE `tenant_id` = {tenantId} AND `name` = packages.`name`
);
COMMIT;

-- ----------------------------

-- Default AIGC apps for new tenants

-- ----------------------------

INSERT INTO `la_tenant_app` (`tenant_id`,`app_code`,`version`,`buy_status`,`shelf_status`,`enable_status`,`expire_time`,`create_time`,`update_time`)
VALUES
({tenantId},'system_default','1.0.0','paid','on','enabled',0,1778000000,1778000000),
({tenantId},'aigc_image','1.1.3','paid','on','enabled',0,1778000000,1778000000),
({tenantId},'aigc_video','1.0.1','paid','on','enabled',0,1778000000,1778000000),
({tenantId},'aigc_digital_human','1.0.1','paid','on','enabled',0,1778000000,1778000000),
({tenantId},'aigc_canvas','1.0.1','paid','on','enabled',0,1778000000,1778000000),
({tenantId},'aigc_ppt','2.0.0','paid','on','enabled',0,1796860800,1796860800),
({tenantId},'aigc_llm','1.1.9','paid','on','enabled',0,1778000000,1778000000),
({tenantId},'aigc_hairstyle','1.0.0','paid','on','enabled',4102415999,1778000000,1778000000),
({tenantId},'aigc_fitting','1.0.0','paid','on','enabled',4102415999,1778000000,1778000000),
({tenantId},'aigc_product_image','1.0.0','paid','on','enabled',4102415999,1778000000,1778000000),
({tenantId},'aigc_style_transfer','1.0.0','paid','on','enabled',4102415999,1778000000,1778000000),
({tenantId},'aigc_photo_restore','1.0.0','paid','on','enabled',4102415999,1778000000,1778000000),
({tenantId},'aigc_model_wear','1.0.0','paid','on','enabled',4102415999,1778000000,1778000000),
({tenantId},'aigc_background_removal','1.0.0','paid','on','enabled',4102415999,1778000000,1778000000),
({tenantId},'aigc_image_translate','1.0.0','paid','on','enabled',4102415999,1778000000,1778000000),
({tenantId},'aigc_one_click_cleanup','1.0.0','paid','on','enabled',4102415999,1778000000,1778000000),
({tenantId},'aigc_product_suite','1.0.0','paid','on','enabled',4102415999,1778000000,1778000000),
({tenantId},'aigc_product_multi_angle','1.0.0','paid','on','enabled',4102415999,1778000000,1778000000),
({tenantId},'aigc_fashion_lookbook','1.0.0','paid','on','enabled',4102415999,1778000000,1778000000),
({tenantId},'aigc_product_promo_video','1.0.0','paid','on','enabled',4102415999,1778000000,1778000000),
({tenantId},'aigc_action_transfer','1.0.0','paid','on','enabled',4102415999,1778000000,1778000000),
({tenantId},'aigc_person_replacement','1.0.0','paid','on','enabled',4102415999,1778000000,1778000000),
({tenantId},'aigc_outpaint','1.0.0','paid','on','enabled',4102415999,1778000000,1778000000),
({tenantId},'aigc_local_redraw','1.0.0','paid','on','enabled',4102415999,1778000000,1778000000),
({tenantId},'aigc_short_drama','1.0.3','paid','on','enabled',4102415999,1778000000,1778000000)
ON DUPLICATE KEY UPDATE `version`=VALUES(`version`),`buy_status`=VALUES(`buy_status`),`shelf_status`=VALUES(`shelf_status`),`enable_status`=VALUES(`enable_status`),`expire_time`=VALUES(`expire_time`),`update_time`=VALUES(`update_time`);

INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`app_code`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`)
VALUES
(9100,{tenantId},0,'M','AIGC生图','el-icon-Picture',100,'','aigc-image','','','',0,1,0,'aigc_image','app','aigc_image',0,1778000000,1778000000),
(9101,{tenantId},@core_tenant_task_log_id,'C','生图列表','el-icon-Picture',90,'app.aigc_image.admin_task/lists','image','apps/aigc_image/task','','',0,1,0,'aigc_image','app','aigc_image_task',0,1778000000,1778000000),
(9102,{tenantId},158,'C','案例广场','el-icon-PictureFilled',98,'case_gallery.case/lists','case-gallery','case_gallery/index','/case-gallery','',0,1,0,'system_default','core','core_tenant_case_gallery',1,1778000000,1778000000),
(9300,{tenantId},9102,'A','应用选项','',0,'case_gallery.case/apps','','','','',0,0,0,'system_default','core','core_tenant_case_gallery_apps',1,1778000000,1778000000),
(9301,{tenantId},9102,'A','详情','',0,'case_gallery.case/detail','','','','',0,0,0,'system_default','core','core_tenant_case_gallery_detail',1,1778000000,1778000000),
(9302,{tenantId},9102,'A','保存','',0,'case_gallery.case/save','','','','',0,0,0,'system_default','core','core_tenant_case_gallery_save',1,1778000000,1778000000),
(9303,{tenantId},9102,'A','任务加入','',0,'case_gallery.case/fromTask','','','','',0,0,0,'system_default','core','core_tenant_case_gallery_from_task',1,1778000000,1778000000),
(9304,{tenantId},9102,'A','修改状态','',0,'case_gallery.case/status','','','','',0,0,0,'system_default','core','core_tenant_case_gallery_status',1,1778000000,1778000000),
(9305,{tenantId},9102,'A','删除','',0,'case_gallery.case/delete','','','','',0,0,0,'system_default','core','core_tenant_case_gallery_delete',1,1778000000,1778000000),
(9307,{tenantId},158,'C','消息公告','el-icon-Bell',97,'notice.pc_notice/lists','notice','message/pc_notice/index','','',0,1,0,'system_default','core','core_tenant_pc_notice',1,1782691200,1782691200),
(9308,{tenantId},9307,'A','详情','',0,'notice.pc_notice/detail','','','','',0,0,0,'system_default','core','core_tenant_pc_notice_detail',1,1782691200,1782691200),
(9309,{tenantId},9307,'A','新增','',0,'notice.pc_notice/add','','','','',0,0,0,'system_default','core','core_tenant_pc_notice_add',1,1782691200,1782691200),
(9310,{tenantId},9307,'A','编辑','',0,'notice.pc_notice/edit','','','','',0,0,0,'system_default','core','core_tenant_pc_notice_edit',1,1782691200,1782691200),
(9311,{tenantId},9307,'A','删除','',0,'notice.pc_notice/delete','','','','',0,0,0,'system_default','core','core_tenant_pc_notice_delete',1,1782691200,1782691200),
(9312,{tenantId},9307,'A','状态','',0,'notice.pc_notice/status','','','','',0,0,0,'system_default','core','core_tenant_pc_notice_status',1,1782691200,1782691200),
(9104,{tenantId},9100,'C','用量统计','',0,'app.aigc_image.admin/stat','stat','apps/aigc_image/stat','','',0,1,0,'aigc_image','app','aigc_image_stat',0,1778000000,1778000000);

INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`app_code`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`)
VALUES
(9105,{tenantId},0,'M','AIGC视频','el-icon-Picture',100,'','aigc-video','','','',0,1,0,'aigc_video','app','aigc_video',0,1778000000,1778000000),
(9106,{tenantId},@core_tenant_task_log_id,'C','视频列表','el-icon-VideoCamera',80,'app.aigc_video.admin_task/lists','video','apps/aigc_video/task','','',0,1,0,'aigc_video','app','aigc_video_task',0,1778000000,1778000000),
(9108,{tenantId},9105,'C','通道调价','',0,'app.aigc_video.channel/lists','channel-price','apps/aigc_video/channel-price','','',0,1,0,'aigc_video','app','aigc_video_channel_price',0,1778000000,1778000000),
(9109,{tenantId},9105,'C','用量统计','',0,'app.aigc_video.admin/stat','stat','apps/aigc_video/stat','','',0,1,0,'aigc_video','app','aigc_video_stat',0,1778000000,1778000000);

INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`app_code`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`)
VALUES
(9110,{tenantId},0,'M','数字人视频','el-icon-Picture',100,'','aigc-digital-human','','','',0,1,0,'aigc_digital_human','app','aigc_digital_human',0,1778000000,1778000000),
(9111,{tenantId},9110,'C','合成任务','',0,'app.aigc_digital_human.admin_task/lists','task','apps/aigc_digital_human/task','','',0,1,0,'aigc_digital_human','app','aigc_digital_human_task',0,1778000000,1778000000),
(9113,{tenantId},9110,'M','形象管理','',0,'','avatar-manage','','','',0,1,0,'aigc_digital_human','app','aigc_digital_human_avatar_manage',0,1778000000,1778000000),
(9114,{tenantId},9113,'C','公共形象','',0,'app.aigc_digital_human.public_avatar/lists','public-avatar','apps/aigc_digital_human/public-avatar','','',0,1,0,'aigc_digital_human','app','aigc_digital_human_public_avatar',0,1778000000,1778000000),
(9115,{tenantId},9113,'C','用户形象','',0,'app.aigc_digital_human.user_avatar/lists','user-avatar','apps/aigc_digital_human/user-avatar','','',0,1,0,'aigc_digital_human','app','aigc_digital_human_user_avatar',0,1778000000,1778000000),
(9116,{tenantId},9110,'M','音色管理','',0,'','voice-manage','','','',0,1,0,'aigc_digital_human','app','aigc_digital_human_voice_manage',0,1778000000,1778000000),
(9117,{tenantId},9116,'C','公共音色','',0,'app.aigc_digital_human.public_voice/lists','public-voice','apps/aigc_digital_human/public-voice','','',0,1,0,'aigc_digital_human','app','aigc_digital_human_public_voice',0,1778000000,1778000000),
(9118,{tenantId},9116,'C','用户音色','',0,'app.aigc_digital_human.user_voice/lists','user-voice','apps/aigc_digital_human/user-voice','','',0,1,0,'aigc_digital_human','app','aigc_digital_human_user_voice',0,1778000000,1778000000),
(9119,{tenantId},9110,'C','通道调价','',0,'app.aigc_digital_human.channel/lists','channel-price','apps/aigc_digital_human/channel-price','','',0,1,0,'aigc_digital_human','app','aigc_digital_human_channel_price',0,1778000000,1778000000),
(9120,{tenantId},9110,'C','用量统计','',0,'app.aigc_digital_human.admin/stat','stat','apps/aigc_digital_human/stat','','',0,1,0,'aigc_digital_human','app','aigc_digital_human_stat',0,1778000000,1778000000);

INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`app_code`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`)
VALUES
(9220,{tenantId},0,'M','AI换发型','el-icon-MagicStick',92,'','aigc-hairstyle','','','',0,1,0,'aigc_hairstyle','app','aigc_hairstyle',0,1778000000,1778000000),
(9221,{tenantId},9220,'C','基础配置','',20,'app.aigc_hairstyle.config/detail','config','apps/aigc_hairstyle/config','','',0,1,0,'aigc_hairstyle','app','aigc_hairstyle_config',0,1778000000,1778000000),
(9223,{tenantId},9220,'C','任务记录','',10,'app.aigc_hairstyle.task/lists','task','apps/aigc_hairstyle/task','','',0,1,0,'aigc_hairstyle','app','aigc_hairstyle_task',0,1778000000,1778000000);

INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`app_code`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`)
VALUES
(9162,{tenantId},0,'M','AI试衣','el-icon-Camera',91,'','aigc-fitting','','','',0,1,0,'aigc_fitting','app','aigc_fitting',0,1778000000,1778000000),
(9163,{tenantId},9162,'C','基础配置','',0,'app.aigc_fitting.config/detail','config','apps/aigc_fitting/config','','',0,1,0,'aigc_fitting','app','aigc_fitting_config',0,1778000000,1778000000),
(9164,{tenantId},9162,'C','任务记录','',0,'app.aigc_fitting.task/lists','task','apps/aigc_fitting/task','','',0,1,0,'aigc_fitting','app','aigc_fitting_task',0,1778000000,1778000000);

INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`app_code`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`)
VALUES
(9165,{tenantId},0,'M','AI商品图','el-icon-Picture',90,'','aigc-product-image','','','',0,1,0,'aigc_product_image','app','aigc_product_image',0,1778000000,1778000000),
(9166,{tenantId},9165,'C','基础配置','',40,'app.aigc_product_image.config/detail','config','apps/aigc_product_image/config','','',0,1,0,'aigc_product_image','app','aigc_product_image_config',0,1778000000,1778000000),
(9167,{tenantId},9165,'C','场景分类','',30,'app.aigc_product_image.scene_category/lists','category','apps/aigc_product_image/category','','',0,1,0,'aigc_product_image','app','aigc_product_image_category',0,1778000000,1778000000),
(9168,{tenantId},9165,'C','场景模板','',20,'app.aigc_product_image.scene_template/lists','template','apps/aigc_product_image/template','','',0,1,0,'aigc_product_image','app','aigc_product_image_template',0,1778000000,1778000000),
(9169,{tenantId},9165,'C','任务记录','',10,'app.aigc_product_image.task/lists','task','apps/aigc_product_image/task','','',0,1,0,'aigc_product_image','app','aigc_product_image_task',0,1778000000,1778000000);

INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`app_code`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`)
VALUES
(9170,{tenantId},0,'M','图片风格化','el-icon-Picture',90,'','aigc-style-transfer','','','',0,1,0,'aigc_style_transfer','app','aigc_style_transfer',0,1778000000,1778000000),
(9171,{tenantId},9170,'C','基础配置','',40,'app.aigc_style_transfer.config/detail','config','apps/aigc_style_transfer/config','','',0,1,0,'aigc_style_transfer','app','aigc_style_transfer_config',0,1778000000,1778000000),
(9172,{tenantId},9170,'C','风格分类','',30,'app.aigc_style_transfer.style_category/lists','category','apps/aigc_style_transfer/category','','',0,1,0,'aigc_style_transfer','app','aigc_style_transfer_category',0,1778000000,1778000000),
(9173,{tenantId},9170,'C','风格模板','',20,'app.aigc_style_transfer.style_template/lists','template','apps/aigc_style_transfer/template','','',0,1,0,'aigc_style_transfer','app','aigc_style_transfer_template',0,1778000000,1778000000),
(9174,{tenantId},9170,'C','任务记录','',10,'app.aigc_style_transfer.task/lists','task','apps/aigc_style_transfer/task','','',0,1,0,'aigc_style_transfer','app','aigc_style_transfer_task',0,1778000000,1778000000);

INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`app_code`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`)
VALUES
(9175,{tenantId},0,'M','老照片修复','el-icon-Picture',89,'','aigc-photo-restore','','','',0,1,0,'aigc_photo_restore','app','aigc_photo_restore',0,1778000000,1778000000),
(9176,{tenantId},9175,'C','基础配置','',40,'app.aigc_photo_restore.config/detail','config','apps/aigc_photo_restore/config','','',0,1,0,'aigc_photo_restore','app','aigc_photo_restore_config',0,1778000000,1778000000),
(9177,{tenantId},9175,'C','修复类型','',30,'app.aigc_photo_restore.restore_type/lists','restore-type','apps/aigc_photo_restore/restore-type','','',0,1,0,'aigc_photo_restore','app','aigc_photo_restore_type',0,1778000000,1778000000),
(9178,{tenantId},9175,'C','价格配置','',20,'app.aigc_photo_restore.price/detail','price','apps/aigc_photo_restore/price','','',0,1,0,'aigc_photo_restore','app','aigc_photo_restore_price',0,1778000000,1778000000),
(9179,{tenantId},9175,'C','任务记录','',10,'app.aigc_photo_restore.task/lists','task','apps/aigc_photo_restore/task','','',0,1,0,'aigc_photo_restore','app','aigc_photo_restore_task',0,1778000000,1778000000);

INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`app_code`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`)
VALUES
(9180,{tenantId},0,'M','模特穿戴','el-icon-Picture',88,'','aigc-model-wear','','','',0,1,0,'aigc_model_wear','app','aigc_model_wear',0,1778000000,1778000000),
(9181,{tenantId},9180,'C','基础配置','',40,'app.aigc_model_wear.config/detail','config','apps/aigc_model_wear/config','','',0,1,0,'aigc_model_wear','app','aigc_model_wear_config',0,1778000000,1778000000),
(9182,{tenantId},9180,'C','价格配置','',30,'app.aigc_model_wear.price/detail','price','apps/aigc_model_wear/price','','',0,1,0,'aigc_model_wear','app','aigc_model_wear_price',0,1778000000,1778000000),
(9183,{tenantId},9180,'C','任务记录','',10,'app.aigc_model_wear.task/lists','task','apps/aigc_model_wear/task','','',0,1,0,'aigc_model_wear','app','aigc_model_wear_task',0,1778000000,1778000000);

INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`app_code`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`)
VALUES
(9184,{tenantId},0,'M','图片去背景','el-icon-Picture',87,'','aigc-background-removal','','','',0,1,0,'aigc_background_removal','app','aigc_background_removal',0,1778000000,1778000000),
(9185,{tenantId},9184,'C','基础配置','',40,'app.aigc_background_removal.config/detail','config','apps/aigc_background_removal/config','','',0,1,0,'aigc_background_removal','app','aigc_background_removal_config',0,1778000000,1778000000),
(9186,{tenantId},9184,'C','价格配置','',30,'app.aigc_background_removal.price/detail','price','apps/aigc_background_removal/price','','',0,1,0,'aigc_background_removal','app','aigc_background_removal_price',0,1778000000,1778000000),
(9187,{tenantId},9184,'C','任务记录','',10,'app.aigc_background_removal.task/lists','task','apps/aigc_background_removal/task','','',0,1,0,'aigc_background_removal','app','aigc_background_removal_task',0,1778000000,1778000000);

INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`app_code`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`)
VALUES
(9188,{tenantId},0,'M','图片翻译','el-icon-Picture',86,'','aigc-image-translate','','','',0,1,0,'aigc_image_translate','app','aigc_image_translate',0,1778000000,1778000000),
(9189,{tenantId},9188,'C','基础配置','',40,'app.aigc_image_translate.config/detail','config','apps/aigc_image_translate/config','','',0,1,0,'aigc_image_translate','app','aigc_image_translate_config',0,1778000000,1778000000),
(9190,{tenantId},9188,'C','价格配置','',30,'app.aigc_image_translate.price/detail','price','apps/aigc_image_translate/price','','',0,1,0,'aigc_image_translate','app','aigc_image_translate_price',0,1778000000,1778000000),
(9191,{tenantId},9188,'C','任务记录','',10,'app.aigc_image_translate.task/lists','task','apps/aigc_image_translate/task','','',0,1,0,'aigc_image_translate','app','aigc_image_translate_task',0,1778000000,1778000000);


INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`app_code`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`)
VALUES
(9192,{tenantId},0,'M','一键消除','el-icon-Picture',85,'','aigc-one-click-cleanup','','','',0,1,0,'aigc_one_click_cleanup','app','aigc_one_click_cleanup',0,1778000000,1778000000),
(9193,{tenantId},9192,'C','基础配置','',40,'app.aigc_one_click_cleanup.config/detail','config','apps/aigc_one_click_cleanup/config','','',0,1,0,'aigc_one_click_cleanup','app','aigc_one_click_cleanup_config',0,1778000000,1778000000),
(9194,{tenantId},9192,'C','消除选项','',35,'app.aigc_one_click_cleanup.option/lists','option','apps/aigc_one_click_cleanup/option','','',0,1,0,'aigc_one_click_cleanup','app','aigc_one_click_cleanup_option',0,1778000000,1778000000),
(9195,{tenantId},9192,'C','价格配置','',30,'app.aigc_one_click_cleanup.price/detail','price','apps/aigc_one_click_cleanup/price','','',0,1,0,'aigc_one_click_cleanup','app','aigc_one_click_cleanup_price',0,1778000000,1778000000),
(9196,{tenantId},9192,'C','任务记录','',10,'app.aigc_one_click_cleanup.task/lists','task','apps/aigc_one_click_cleanup/task','','',0,1,0,'aigc_one_click_cleanup','app','aigc_one_click_cleanup_task',0,1778000000,1778000000);

INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`app_code`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`)
VALUES

(50000,{tenantId},0,'M','AI商品套图','el-icon-Picture',85,'','aigc-product-suite','','','',0,1,0,'aigc_product_suite','app','aigc_product_suite',0,1778000000,1778000000),
(50001,{tenantId},50000,'C','基础配置','',40,'app.aigc_product_suite.config/detail','config','apps/aigc_product_suite/config','','',0,1,0,'aigc_product_suite','app','aigc_product_suite_config',0,1778000000,1778000000),
(50002,{tenantId},50000,'C','模块配置','',35,'app.aigc_product_suite.module/lists','module','apps/aigc_product_suite/module','','',0,1,0,'aigc_product_suite','app','aigc_product_suite_module',0,1778000000,1778000000),
(50003,{tenantId},50000,'C','价格配置','',30,'app.aigc_product_suite.price/detail','price','apps/aigc_product_suite/price','','',0,1,0,'aigc_product_suite','app','aigc_product_suite_price',0,1778000000,1778000000),
(50004,{tenantId},50000,'C','任务记录','',10,'app.aigc_product_suite.task/lists','task','apps/aigc_product_suite/task','','',0,1,0,'aigc_product_suite','app','aigc_product_suite_task',0,1778000000,1778000000),
(50005,{tenantId},0,'M','商品多角度','el-icon-Picture',84,'','aigc-product-multi-angle','','','',0,1,0,'aigc_product_multi_angle','app','aigc_product_multi_angle',0,1778000000,1778000000),
(50006,{tenantId},50005,'C','基础配置','',40,'app.aigc_product_multi_angle.config/detail','config','apps/aigc_product_multi_angle/config','','',0,1,0,'aigc_product_multi_angle','app','aigc_product_multi_angle_config',0,1778000000,1778000000),
(50007,{tenantId},50005,'C','视角选项','',35,'app.aigc_product_multi_angle.view/lists','view','apps/aigc_product_multi_angle/view','','',0,1,0,'aigc_product_multi_angle','app','aigc_product_multi_angle_view',0,1778000000,1778000000),
(50008,{tenantId},50005,'C','价格配置','',30,'app.aigc_product_multi_angle.price/detail','price','apps/aigc_product_multi_angle/price','','',0,1,0,'aigc_product_multi_angle','app','aigc_product_multi_angle_price',0,1778000000,1778000000),
(50009,{tenantId},50005,'C','任务记录','',10,'app.aigc_product_multi_angle.task/lists','task','apps/aigc_product_multi_angle/task','','',0,1,0,'aigc_product_multi_angle','app','aigc_product_multi_angle_task',0,1778000000,1778000000);

INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`app_code`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`)
VALUES
(9202,{tenantId},0,'M','产品宣传视频','el-icon-VideoCamera',83,'','aigc-product-promo-video','','','',0,1,0,'aigc_product_promo_video','app','aigc_product_promo_video',0,1778000000,1778000000),
(9203,{tenantId},9202,'C','基础配置','',40,'app.aigc_product_promo_video.config/detail','config','apps/aigc_product_promo_video/config','','',0,1,0,'aigc_product_promo_video','app','aigc_product_promo_video_config',0,1778000000,1778000000),
(9204,{tenantId},9202,'C','视频类型','',35,'app.aigc_product_promo_video.type/lists','type','apps/aigc_product_promo_video/type','','',0,1,0,'aigc_product_promo_video','app','aigc_product_promo_video_type',0,1778000000,1778000000),
(9206,{tenantId},9202,'C','任务记录','',10,'app.aigc_product_promo_video.task/lists','task','apps/aigc_product_promo_video/task','','',0,1,0,'aigc_product_promo_video','app','aigc_product_promo_video_task',0,1778000000,1778000000);

INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`app_code`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`)
VALUES
(9212,{tenantId},0,'M','动作迁移','el-icon-VideoCamera',82,'','aigc-action-transfer','','','',0,1,0,'aigc_action_transfer','app','aigc_action_transfer',0,1778000000,1778000000),
(9213,{tenantId},9212,'C','基础配置','',40,'app.aigc_action_transfer.config/detail','config','apps/aigc_action_transfer/config','','',0,1,0,'aigc_action_transfer','app','aigc_action_transfer_config',0,1778000000,1778000000),
(9214,{tenantId},9212,'C','任务记录','',10,'app.aigc_action_transfer.task/lists','task','apps/aigc_action_transfer/task','','',0,1,0,'aigc_action_transfer','app','aigc_action_transfer_task',0,1778000000,1778000000);

INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`app_code`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`)
VALUES
(9224,{tenantId},0,'M','动作替换','el-icon-VideoCamera',82,'','aigc-person-replacement','','','',0,1,0,'aigc_person_replacement','app','aigc_person_replacement',0,1778000000,1778000000),
(9225,{tenantId},9224,'C','基础配置','',40,'app.aigc_person_replacement.config/detail','config','apps/aigc_person_replacement/config','','',0,1,0,'aigc_person_replacement','app','aigc_person_replacement_config',0,1778000000,1778000000),
(9226,{tenantId},9224,'C','任务记录','',10,'app.aigc_person_replacement.task/lists','task','apps/aigc_person_replacement/task','','',0,1,0,'aigc_person_replacement','app','aigc_person_replacement_task',0,1778000000,1778000000);

INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`app_code`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`)
VALUES
(9207,{tenantId},0,'M','无缝扩图','el-icon-Picture',82,'','aigc-outpaint','','','',0,1,0,'aigc_outpaint','app','aigc_outpaint',0,1778000000,1778000000),
(9208,{tenantId},9207,'C','基础配置','',40,'app.aigc_outpaint.config/detail','config','apps/aigc_outpaint/config','','',0,1,0,'aigc_outpaint','app','aigc_outpaint_config',0,1778000000,1778000000),
(9209,{tenantId},9207,'C','价格配置','',30,'app.aigc_outpaint.price/detail','price','apps/aigc_outpaint/price','','',0,1,0,'aigc_outpaint','app','aigc_outpaint_price',0,1778000000,1778000000),
(9210,{tenantId},9207,'C','任务记录','',10,'app.aigc_outpaint.task/lists','task','apps/aigc_outpaint/task','','',0,1,0,'aigc_outpaint','app','aigc_outpaint_task',0,1778000000,1778000000);

INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`app_code`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`)
VALUES
(50100,{tenantId},0,'M','局部重绘','el-icon-Picture',81,'','aigc-local-redraw','','','',0,1,0,'aigc_local_redraw','app','aigc_local_redraw',0,1778000000,1778000000),
(50101,{tenantId},50100,'C','基础配置','',40,'app.aigc_local_redraw.config/detail','config','apps/aigc_local_redraw/config','','',0,1,0,'aigc_local_redraw','app','aigc_local_redraw_config',0,1778000000,1778000000),
(50102,{tenantId},50100,'C','任务记录','',10,'app.aigc_local_redraw.task/lists','task','apps/aigc_local_redraw/task','','',0,1,0,'aigc_local_redraw','app','aigc_local_redraw_task',0,1778000000,1778000000);

INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`app_code`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`)
VALUES
(9320,{tenantId},0,'M','AI短剧','el-icon-VideoCamera',80,'','aigc-short-drama','','','',0,1,0,'aigc_short_drama','app','aigc_short_drama',0,1778000000,1778000000),
(9321,{tenantId},9320,'C','AI短剧','',40,'app.aigc_short_drama.config/detail','','apps/aigc_short_drama/config','aigc-short-drama/config','',0,0,0,'aigc_short_drama','app','aigc_short_drama_index',0,1778000000,1778000000),
(9322,{tenantId},9320,'C','基础配置','',30,'app.aigc_short_drama.config/detail','config','apps/aigc_short_drama/config','','',0,1,0,'aigc_short_drama','app','aigc_short_drama_config',0,1778000000,1778000000),
(9323,{tenantId},9320,'C','剧本列表','',20,'app.aigc_short_drama.script_task/lists','project','apps/aigc_short_drama/project','','',0,1,0,'aigc_short_drama','app','aigc_short_drama_project',0,1778000000,1778000000),
(9324,{tenantId},9320,'C','主体列表','',19,'app.aigc_short_drama.subject_task/lists','subject-task','apps/aigc_short_drama/subject-task','','',0,1,0,'aigc_short_drama','app','aigc_short_drama_subject_task',0,1778000000,1778000000),
(9325,{tenantId},9320,'C','场景列表','',18,'app.aigc_short_drama.scene_task/lists','scene-task','apps/aigc_short_drama/scene-task','','',0,1,0,'aigc_short_drama','app','aigc_short_drama_scene_task',0,1778000000,1778000000),
(9326,{tenantId},9320,'C','分镜列表','',17,'app.aigc_short_drama.storyboard/lists','storyboard','apps/aigc_short_drama/storyboard','','',0,1,0,'aigc_short_drama','app','aigc_short_drama_storyboard',0,1778000000,1778000000),
(9327,{tenantId},9320,'C','创作任务','',19,'app.aigc_short_drama.generation_task/lists','creation-task','apps/aigc_short_drama/creation-task','','',0,1,0,'aigc_short_drama','app','aigc_short_drama_creation_task',0,1778000000,1778000000),
(9329,{tenantId},9320,'C','灵感素材','',10,'app.aigc_short_drama.inspiration/lists','inspiration','apps/aigc_short_drama/inspiration','','',0,1,0,'aigc_short_drama','app','aigc_short_drama_inspiration',0,1778000000,1778000000),
(9330,{tenantId},9320,'C','主体库','',9,'app.aigc_short_drama.subject/lists','subject','apps/aigc_short_drama/subject','','',0,1,0,'aigc_short_drama','app','aigc_short_drama_subject',0,1778000000,1778000000),
(9331,{tenantId},9320,'C','画风库','',8,'app.aigc_short_drama.style/lists','style','apps/aigc_short_drama/style','','',0,1,0,'aigc_short_drama','app','aigc_short_drama_style',0,1778000000,1778000000),
(9332,{tenantId},9320,'C','声音库','',7,'app.aigc_short_drama.public_voice/lists','public-voice','apps/aigc_short_drama/public-voice','','',0,1,0,'aigc_short_drama','app','aigc_short_drama_public_voice',0,1778000000,1778000000);


INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`app_code`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`)
VALUES
(9121,{tenantId},0,'M','无限画布','el-icon-Share',96,'','aigc-canvas','','','',0,1,0,'aigc_canvas','app','aigc_canvas',0,1778000000,1778000000),
(9122,{tenantId},9121,'C','用量统计','',10,'app.aigc_canvas.admin/stat','stat','apps/aigc_canvas/stat','','',0,1,0,'aigc_canvas','app','aigc_canvas_stat',0,1778000000,1778000000),
(9124,{tenantId},9121,'C','创作任务','',20,'app.aigc_canvas.admin_run/lists','run','apps/aigc_canvas/run','','',0,1,0,'aigc_canvas','app','aigc_canvas_run',0,1778000000,1778000000);



INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`app_code`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`)
VALUES
(9126,{tenantId},0,'M','AIGC对话','el-icon-ChatDotRound',100,'','aigc-llm','','','',0,1,0,'aigc_llm','app','aigc_llm',0,1778000000,1778000000),
(9127,{tenantId},9126,'C','基础配置','',0,'app.aigc_llm.config/detail','config','apps/aigc_llm/config','','',0,1,0,'aigc_llm','app','aigc_llm_config',0,1778000000,1778000000),
(9130,{tenantId},9126,'C','会话记录','',0,'app.aigc_llm.admin_session/lists','session','apps/aigc_llm/session','','',0,1,0,'aigc_llm','app','aigc_llm_session',0,1778000000,1778000000),
(9131,{tenantId},9126,'C','敏感词','',0,'app.aigc_llm.admin/sensitiveWord','sensitive-word','apps/aigc_llm/sensitive-word','','',0,1,0,'aigc_llm','app','aigc_llm_sensitive_word',0,1778000000,1778000000),
(9132,{tenantId},9126,'C','用量统计','',0,'app.aigc_llm.admin/stat','stat','apps/aigc_llm/stat','','',0,1,0,'aigc_llm','app','aigc_llm_stat',0,1778000000,1778000000);

INSERT INTO `la_tenant_system_menu_{tenantSn}` (`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`app_code`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`)
VALUES
(9133,{tenantId},9100,'C','基础配置','',50,'app.aigc_image.config/detail','config','apps/aigc_image/config','','',0,1,0,'aigc_image','app','aigc_image_config',0,1778000000,1778000000),
(9134,{tenantId},9105,'C','基础配置','',50,'app.aigc_video.config/detail','config','apps/aigc_video/config','','',0,1,0,'aigc_video','app','aigc_video_config',0,1778000000,1778000000),
(9135,{tenantId},9110,'C','基础配置','',50,'app.aigc_digital_human.config/detail','config','apps/aigc_digital_human/config','','',0,1,0,'aigc_digital_human','app','aigc_digital_human_config',0,1778000000,1778000000),
(9136,{tenantId},9121,'C','基础配置','',30,'app.aigc_canvas.config/detail','config','apps/aigc_canvas/config','','',0,1,0,'aigc_canvas','app','aigc_canvas_config',0,1778000000,1778000000);

INSERT INTO `la_tenant_system_menu_{tenantSn}` (`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`app_code`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`)
VALUES ({tenantId},0,'M','服饰套图','el-icon-Picture',84,'','aigc-fashion-lookbook','','','',0,1,0,'aigc_fashion_lookbook','app','aigc_fashion_lookbook',0,UNIX_TIMESTAMP(),UNIX_TIMESTAMP());
SET @aigc_fashion_lookbook_id := (
  SELECT `id` FROM `la_tenant_system_menu_{tenantSn}`
  WHERE `tenant_id`={tenantId} AND `source_menu_key`='aigc_fashion_lookbook'
  ORDER BY `id` DESC
  LIMIT 1
);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`app_code`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`)
VALUES
({tenantId},@aigc_fashion_lookbook_id,'C','基础配置','',40,'app.aigc_fashion_lookbook.config/detail','config','apps/aigc_fashion_lookbook/config','','',0,1,0,'aigc_fashion_lookbook','app','aigc_fashion_lookbook_config',0,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()),
({tenantId},@aigc_fashion_lookbook_id,'C','模特预设','',35,'app.aigc_fashion_lookbook.model/lists','model','apps/aigc_fashion_lookbook/model','','',0,1,0,'aigc_fashion_lookbook','app','aigc_fashion_lookbook_model',0,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()),
({tenantId},@aigc_fashion_lookbook_id,'C','价格配置','',30,'app.aigc_fashion_lookbook.price/detail','price','apps/aigc_fashion_lookbook/price','','',0,1,0,'aigc_fashion_lookbook','app','aigc_fashion_lookbook_price',0,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()),
({tenantId},@aigc_fashion_lookbook_id,'C','任务记录','',10,'app.aigc_fashion_lookbook.task/lists','task','apps/aigc_fashion_lookbook/task','','',0,1,0,'aigc_fashion_lookbook','app','aigc_fashion_lookbook_task',0,UNIX_TIMESTAMP(),UNIX_TIMESTAMP());

-- ----------------------------
-- Records of la_tenant_dept
-- ----------------------------
BEGIN;
INSERT INTO `la_tenant_dept_{tenantSn}`
VALUES (1, {tenantId}, '公司', 0, 0, 'boss', '12345698745', 1, 1650592684, 1653640368, NULL);
COMMIT;


-- ----------------------------
-- Records of la_decorate_tabbar
-- ----------------------------
BEGIN;
INSERT INTO `la_decorate_tabbar_{tenantSn}`
VALUES (1, {tenantId}, '首页', 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/3f0d8e25b90a247e856f26b1e8daeccb4c497047f160812d131b374898c5e8ae.png',
        'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/c8da32dbde97edc8eef3d176c4281a2797fa6ef4cd54a8c5debc47a7c908b370.png',
        '{\"path\":\"/pages/index/index\",\"name\":\"系统首页\",\"type\":\"shop\"}', 1, 1662688157, 1662688157);
INSERT INTO `la_decorate_tabbar_{tenantSn}`
VALUES (2, {tenantId}, '资讯', 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/9d7a69df6afb06ad0267e440470986520ba6cbeb5ee544587ae4bc43e448376a.png',
        'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/a978bb9a1f88c057b219b38a8d778736daebb33780123f0a83514412500eb9b0.png',
        '{\"path\":\"/pages/news/news\",\"name\":\"文章资讯\",\"type\":\"shop\",\"canTab\":\"1\"}', 1, 1662688157,
        1662688157);
INSERT INTO `la_decorate_tabbar_{tenantSn}`
VALUES (3, {tenantId}, '我的', 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/ea0aba22a282bd63b2185da50bab60c5b448954f946167de2f374ed252ed69d0.png',
        'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/e3c455b0cab4f63d6184e442fd2074e791461dded3ffcf0c60e67ca7dd18f541.png',
        '{\"path\":\"/pages/user/user\",\"name\":\"个人中心\",\"type\":\"shop\",\"canTab\":\"1\"}', 1, 1662688157,
        1662688157);
COMMIT;

-- ----------------------------
-- Records of la_decorate_page
-- ----------------------------
BEGIN;
INSERT INTO `la_decorate_page_{tenantSn}`
VALUES (1, {tenantId}, 1, '系统首页',
        '[{\"title\":\"搜索\",\"name\":\"search\",\"disabled\":1,\"content\":{},\"styles\":{}},{\"title\":\"首页轮播图\",\"name\":\"banner\",\"content\":{\"enabled\":1,\"data\":[{\"image\":\"https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/888cd020a70f8479b2a82b2e048eda3021c359516a5bed52dbe113a2850425a1.png\",\"name\":\"\",\"link\":{\"id\":6,\"name\":\"来自瓷器的爱\",\"path\":\"/pages/news_detail/news_detail\",\"query\":{\"id\":6},\"type\":\"article\"},\"is_show\":\"1\",\"bg\":\"https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/99c40b60d043feba0b08e80f615e1088bdceb976c3ff2a684c7b162d17c45695.png\"},{\"image\":\"https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/6017d421c65fa327c7df005dd984065c4e2c4536ecd26d29eb6491489df59c9c.png\",\"name\":\"\",\"link\":{\"id\":3,\"name\":\"金山电池公布“沪广深市民绿色生活方式”调查结果\",\"path\":\"/pages/news_detail/news_detail\",\"query\":{\"id\":3},\"type\":\"article\"},\"is_show\":\"1\",\"bg\":\"https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/4a500ac75b1f4e9958fd233de76c656f25612b8381cc307a1a6034c0f2c2cf88.png\"},{\"is_show\":\"1\",\"image\":\"https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/511d382e8a42e4ad8b9f6741c8b655f039a15c9ec11816beaf42c6cad0b18438.png\",\"name\":\"\",\"link\":{\"id\":1,\"name\":\"让生活更精致！五款居家好物推荐，实用性超高\",\"path\":\"/pages/news_detail/news_detail\",\"query\":{\"id\":1},\"type\":\"article\"},\"bg\":\"https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/221d72da9d819d36648260aeda1ce7062df529f4bf3f3ecbad770915b6a83350.png\"}],\"style\":1,\"bg_style\":1},\"styles\":{}},{\"title\":\"导航菜单\",\"name\":\"nav\",\"content\":{\"enabled\":1,\"data\":[{\"image\":\"https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/7f750e49a1cf9857e83ccf244c3cd7397a599e6ebb4773ee1854465aba71498e.png\",\"name\":\"资讯中心\",\"link\":{\"path\":\"/pages/news/news\",\"name\":\"文章资讯\",\"type\":\"shop\",\"canTab\":true},\"is_show\":\"1\"},{\"image\":\"https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/ebe3adad8f6eddf773dbc22386750c2823a455013fc5860c423737d402dec373.png\",\"name\":\"个人设置\",\"link\":{\"path\":\"/pages/user_set/user_set\",\"name\":\"个人设置\",\"type\":\"shop\"},\"is_show\":\"1\"},{\"image\":\"https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/5e2f2e91df6104c3de0920be8b40025dc352a8d729f31f9dabe2168f23da9f24.png\",\"name\":\"我的收藏\",\"link\":{\"path\":\"/pages/collection/collection\",\"name\":\"我的收藏\",\"type\":\"shop\"},\"is_show\":\"1\"},{\"image\":\"https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/ea0ad927b9914b8216de767b8ce2c818a7b612f0ebb64eafe1226a527c742fc2.png\",\"name\":\"关于我们\",\"link\":{\"path\":\"/pages/as_us/as_us\",\"name\":\"关于我们\",\"type\":\"shop\"},\"is_show\":\"1\"},{\"image\":\"https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/875e44280cf06540a427769ac4692102332469253edd115c850f1b3e3c164152.png\",\"name\":\"联系客服\",\"link\":{\"path\":\"/pages/customer_service/customer_service\",\"name\":\"联系客服\",\"type\":\"shop\"},\"is_show\":\"1\"}],\"style\":2,\"per_line\":5,\"show_line\":2},\"styles\":{}},{\"title\":\"首页中部轮播图\",\"name\":\"middle-banner\",\"content\":{\"enabled\":1,\"data\":[{\"is_show\":\"1\",\"image\":\"https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/68d18ae19c435cf190e722001b15e90deb0b703400bc244a8773967bea7635d7.png\",\"name\":\"\",\"link\":{\"path\":\"/pages/agreement/agreement\",\"name\":\"隐私政策\",\"query\":{\"type\":\"privacy\"},\"type\":\"shop\"}}]},\"styles\":{}},{\"id\":\"l84almsk2uhyf\",\"title\":\"资讯\",\"name\":\"news\",\"disabled\":1,\"content\":{},\"styles\":{}}]',
        '[{\"title\":\"页面设置\",\"name\":\"page-meta\",\"content\":{\"title\":\"首页\",\"bg_type\":\"0\",\"bg_color\":\"\",\"bg_image\":\"\",\"text_color\":\"2\",\"title_type\":\"1\",\"title_img\":\"\"},\"styles\":{}}]',
        1661757188, 1710989700);
INSERT INTO `la_decorate_page_{tenantSn}`
VALUES (2, {tenantId}, 2, '个人中心',
        '[{\"title\":\"用户信息\",\"name\":\"user-info\",\"disabled\":1,\"content\":{},\"styles\":{}},{\"title\":\"我的服务\",\"name\":\"my-service\",\"content\":{\"style\":1,\"title\":\"我的服务\",\"data\":[{\"image\":\"https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/4c3fd6c494cb7655c4c5d5d76af5ce3654fdc92e5946da89b6ff4d95ea34ad62.png\",\"name\":\"我的收藏\",\"link\":{\"path\":\"/pages/collection/collection\",\"name\":\"我的收藏\",\"type\":\"shop\"},\"is_show\":\"1\"},{\"image\":\"https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/51d6128955c96c350f5e6686a89de63b1455acea1d1b2f7bf10ea4517e049feb.png\",\"name\":\"个人设置\",\"link\":{\"path\":\"/pages/user_set/user_set\",\"name\":\"个人设置\",\"type\":\"shop\"},\"is_show\":\"1\"},{\"image\":\"https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/763352986125a45a070c38ec968b802d462ffa7b48c09d730371d6fb028ec372.png\",\"name\":\"联系客服\",\"link\":{\"path\":\"/pages/customer_service/customer_service\",\"name\":\"联系客服\",\"type\":\"shop\"},\"is_show\":\"1\"},{\"image\":\"https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/760c137fb686efc42313f37f2533c047578961782ad2743d6f596016107f1e62.png\",\"name\":\"我的算力\",\"link\":{\"path\":\"/packages/pages/user_wallet/user_wallet\",\"name\":\"我的算力\",\"type\":\"shop\"},\"is_show\":\"1\"}],\"enabled\":1},\"styles\":{}},{\"title\":\"个人中心广告图\",\"name\":\"user-banner\",\"content\":{\"enabled\":1,\"data\":[{\"image\":\"https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/68d18ae19c435cf190e722001b15e90deb0b703400bc244a8773967bea7635d7.png\",\"name\":\"\",\"link\":{\"path\":\"/pages/customer_service/customer_service\",\"name\":\"联系客服\",\"type\":\"shop\"},\"is_show\":\"1\"},{\"image\":\"https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/6017d421c65fa327c7df005dd984065c4e2c4536ecd26d29eb6491489df59c9c.png\",\"name\":\"\",\"link\":{\"path\":\"/pages/customer_service/customer_service\",\"name\":\"联系客服\",\"type\":\"shop\"},\"is_show\":\"1\"}]},\"styles\":{}}]',
        '[{\"title\":\"页面设置\",\"name\":\"page-meta\",\"content\":{\"title\":\"个人中心\",\"bg_type\":\"0\",\"bg_color\":\"\",\"bg_image\":\"\",\"text_color\":\"2\",\"title_type\":\"1\",\"title_img\":\"\"},\"styles\":{}}]',
        1661757188, 1710933097);
INSERT INTO `la_decorate_page_{tenantSn}`
VALUES (3, {tenantId}, 3, '客服设置',
        '[{\"title\":\"客服设置\",\"name\":\"customer-service\",\"content\":{\"title\":\"添加客服二维码\",\"time\":\"早上 9:30 - 19:00\",\"mobile\":\"1888888888\",\"qrcode\":\"https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/9a2d2c57b26081ebf109d14fc1bc755a5285033b27cc7a0faa183163dd3218f8.png\",\"remark\":\"长按添加客服或拨打客服热线\"},\"styles\":{}}]',
        '', 1661757188, 1710929953);
INSERT INTO `la_decorate_page_{tenantSn}`
VALUES (4, {tenantId}, 4, 'PC设置',
        '[{\"id\":\"lajcn8d0hzhed\",\"title\":\"首页轮播图\",\"name\":\"pc-banner\",\"content\":{\"enabled\":1,\"data\":[{\"image\":\"https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/511d382e8a42e4ad8b9f6741c8b655f039a15c9ec11816beaf42c6cad0b18438.png\",\"name\":\"\",\"link\":{\"path\":\"/pages/news/news\",\"name\":\"文章资讯\",\"type\":\"shop\"}},{\"image\":\"https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/6017d421c65fa327c7df005dd984065c4e2c4536ecd26d29eb6491489df59c9c.png\",\"name\":\"\",\"link\":{\"path\":\"/pages/collection/collection\",\"name\":\"我的收藏\",\"type\":\"shop\"}},{\"image\":\"https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/888cd020a70f8479b2a82b2e048eda3021c359516a5bed52dbe113a2850425a1.png\",\"name\":\"\",\"link\":{}}]},\"styles\":{\"position\":\"absolute\",\"left\":\"40\",\"top\":\"75px\",\"width\":\"750px\",\"height\":\"340px\"}},{\"id\":\"pc_tool_config_default\",\"title\":\"工具配置\",\"name\":\"pc-tool-config\",\"content\":{\"enabled\":1,\"data\":[]},\"styles\":{\"position\":\"absolute\",\"left\":\"820px\",\"top\":\"75px\",\"width\":\"300px\",\"height\":\"120px\"}}]',
        '', 1661757188, 1710990175);
INSERT INTO `la_decorate_page_{tenantSn}`
VALUES (5, {tenantId}, 5, '系统风格',
        '{\"themeColorId\":3,\"topTextColor\":\"white\",\"navigationBarColor\":\"#A74BFD\",\"themeColor1\":\"#A74BFD\",\"themeColor2\":\"#CB60FF\",\"buttonColor\":\"white\"}',
        '', 1710410915, 1710990415);
COMMIT;


INSERT INTO `la_tenant_system_menu_{tenantSn}` (`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`app_code`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`)
SELECT {tenantId}, `id`, 'A', '修改密码', '', 1, 'user.user/resetPassword', '', '', '', '', 0, 1, 0, '', 'core', 'core_tenant_consumer_reset_password', 1, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()
FROM `la_tenant_system_menu_{tenantSn}`
WHERE `tenant_id` = {tenantId} AND `type` = 'C' AND `paths` = 'lists' AND `component` = 'consumer/lists/detail'
  AND NOT EXISTS (
    SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` existing_menu
    WHERE existing_menu.`tenant_id` = {tenantId}
      AND (existing_menu.`source_menu_key` = 'core_tenant_consumer_reset_password'
        OR existing_menu.`perms` = 'user.user/resetPassword')
  );

INSERT IGNORE INTO `la_tenant_system_menu_{tenantSn}`
(`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`app_code`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`)
VALUES
(9000,{tenantId},0,'M','应用管理','el-icon-Grid',60,'','apps','','','',0,1,0,'','core','core_tenant_app_center',1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()),
(9001,{tenantId},9000,'C','应用市场','el-icon-Shop',100,'app/market','market','app/market/index','','',0,1,0,'','core','core_tenant_app_market',1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()),
(9002,{tenantId},9000,'C','我的应用','el-icon-Menu',90,'app/my','my','app/my/index','','',0,0,0,'','core','core_tenant_my_app',1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP());

INSERT IGNORE INTO `la_tenant_system_menu_{tenantSn}`
(`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`app_code`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`)
VALUES
(9410,{tenantId},28,'C','新手教程','el-icon-Guide',95,'setting.web.web_setting/getTutorial','tutorial','setting/website/tutorial','','',0,1,0,'','core','core_tenant_tutorial',1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()),
(9411,{tenantId},9410,'A','保存','',0,'setting.web.web_setting/setTutorial','','','','',0,0,0,'','core','core_tenant_tutorial_save',1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP());

INSERT IGNORE INTO `la_tenant_system_menu_{tenantSn}`
(`id`,`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`app_code`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`)
VALUES
(9400,{tenantId},158,'C','客服设置','el-icon-Service',35,'setting.customer_service/getConfig','customer-service','setting/customer_service/index','','',0,1,0,'','core','core_tenant_customer_service',1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()),
(9401,{tenantId},9400,'A','保存','',0,'setting.customer_service/setConfig','','','','',0,1,0,'','core','core_tenant_customer_service_save',1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()),
(9402,{tenantId},9400,'A','反馈列表','',0,'setting.pc_feedback/lists','','','','',0,0,0,'','core','core_tenant_pc_feedback_lists',1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()),
(9403,{tenantId},9400,'A','处理反馈','',0,'setting.pc_feedback/reply','','','','',0,0,0,'','core','core_tenant_pc_feedback_reply',1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP());

UPDATE `la_tenant_system_menu_{tenantSn}` SET `pid`=28,`sort`=10 WHERE `id`=4;
UPDATE `la_tenant_system_menu_{tenantSn}` SET `pid`=28,`sort`=20 WHERE `id`=25;
UPDATE `la_tenant_system_menu_{tenantSn}` SET `pid`=28,`sort`=90 WHERE `id`=148;
UPDATE `la_tenant_system_menu_{tenantSn}` SET `app_code`='',`source`='core',`source_menu_key`='core_tenant_storage',`is_core`=1 WHERE `id`=54;
UPDATE `la_tenant_system_menu_{tenantSn}` SET `app_code`='',`source`='core',`source_menu_key`='core_tenant_storage_setup',`is_core`=1 WHERE `id`=55;
UPDATE `la_tenant_system_menu_{tenantSn}` SET `app_code`='',`source`='core',`source_menu_key`='core_tenant_storage_change',`is_core`=1 WHERE `id`=56;
UPDATE `la_tenant_system_menu_{tenantSn}` SET `app_code`='',`source`='core',`source_menu_key`='core_tenant_storage_detail',`is_core`=1 WHERE `id`=57;
UPDATE `la_tenant_system_menu_{tenantSn}` SET `pid`=@core_tenant_task_log_id,`name`='应用日志',`sort`=100,`perms`='ai_task/lists',`paths`='application',`component`='consumer/task/index',`app_code`='',`source`='core',`source_menu_key`='core_ai_task_tenant',`is_core`=1 WHERE `id`=9016;
UPDATE `la_tenant_system_menu_{tenantSn}` SET `app_code`='',`source`='core',`source_menu_key`='core_ai_task_tenant_detail',`is_core`=1 WHERE `id`=9017;
UPDATE `la_tenant_system_menu_{tenantSn}` SET `app_code`='',`source`='core',`source_menu_key`='core_ai_task_tenant_query',`is_core`=1 WHERE `id`=9018;
UPDATE `la_tenant_system_menu_{tenantSn}` SET `type`='M',`name`='系统应用',`paths`='system-default',`component`='',`icon`='el-icon-Setting',`pid`=9000,`sort`=10,`app_code`='system_default',`source`='core',`source_menu_key`='core_tenant_system_default',`is_core`=1 WHERE `id`=158;
UPDATE `la_tenant_system_menu_{tenantSn}` SET `is_show`=0 WHERE `source_menu_key`='core_tenant_my_app';
UPDATE `la_tenant_system_menu_{tenantSn}` SET `pid`=158,`sort`=10 WHERE `id`=159;
UPDATE `la_tenant_system_menu_{tenantSn}` SET `pid`=158,`sort`=20 WHERE `id`=70;
UPDATE `la_tenant_system_menu_{tenantSn}` SET `pid`=158,`sort`=30 WHERE `id`=101;
UPDATE `la_tenant_system_menu_{tenantSn}` SET `pid`=158,`sort`=40 WHERE `id`=63;
UPDATE `la_tenant_system_menu_{tenantSn}` SET `name`='模板管理',`pid`=96,`sort`=100,`perms`='decorate.template/lists',`paths`='template',`component`='decoration/template/index',`is_show`=1 WHERE `id`=97;
UPDATE `la_tenant_system_menu_{tenantSn}` SET `is_show`=0 WHERE `id` IN (99,142,173,175,176);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`app_code`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`)
VALUES ({tenantId},0,'M','贴牌管理','el-icon-Connection',650,'','brand','','','',0,1,0,'','core','core_tenant_brand',1,1782604800,1782604800);
SET @core_tenant_brand_id := LAST_INSERT_ID();
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`app_code`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`)
VALUES
({tenantId},@core_tenant_brand_id,'C','贴牌套餐','el-icon-PriceTag',100,'brand.package/lists','package','brand/package','','',0,1,0,'','core','core_tenant_brand_package',1,1782604800,1782604800),
({tenantId},@core_tenant_brand_id,'C','额度购买','el-icon-ShoppingCart',90,'brand.quota/orders','quota','brand/quota','','',0,1,0,'','core','core_tenant_brand_quota',1,1782604800,1782604800),
({tenantId},@core_tenant_brand_id,'C','订单管理','el-icon-Document',80,'brand.order/lists','order','brand/order','','',0,1,0,'','core','core_tenant_brand_order',1,1782604800,1782604800);
SET @core_tenant_brand_package_id := (
  SELECT `id` FROM `la_tenant_system_menu_{tenantSn}`
  WHERE `tenant_id` = {tenantId} AND `source_menu_key` = 'core_tenant_brand_package'
  ORDER BY `id` DESC
  LIMIT 1
);
SET @core_tenant_brand_quota_id := (
  SELECT `id` FROM `la_tenant_system_menu_{tenantSn}`
  WHERE `tenant_id` = {tenantId} AND `source_menu_key` = 'core_tenant_brand_quota'
  ORDER BY `id` DESC
  LIMIT 1
);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`app_code`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`)
VALUES
({tenantId},@core_tenant_brand_package_id,'A','保存定价','',0,'brand.package/savePrice','','','','',0,0,0,'','core','core_tenant_brand_package_save',1,1782604800,1782604800),
({tenantId},@core_tenant_brand_quota_id,'A','套餐列表','',0,'brand.quota/packages','','','','',0,0,0,'','core','core_tenant_brand_quota_packages',1,1782604800,1782604800),
({tenantId},@core_tenant_brand_quota_id,'A','创建订单','',0,'brand.quota/createOrder','','','','',0,0,0,'','core','core_tenant_brand_quota_create',1,1782604800,1782604800),
({tenantId},@core_tenant_brand_quota_id,'A','支付方式','',0,'brand.pay/payWay','','','','',0,0,0,'','core','core_tenant_brand_pay_way',1,1782604800,1782604800),
({tenantId},@core_tenant_brand_quota_id,'A','预支付','',0,'brand.pay/prepay','','','','',0,0,0,'','core','core_tenant_brand_pay_prepay',1,1782604800,1782604800),
({tenantId},@core_tenant_brand_quota_id,'A','支付状态','',0,'brand.pay/payStatus','','','','',0,0,0,'','core','core_tenant_brand_pay_status',1,1782604800,1782604800);

INSERT INTO `la_tenant_system_menu_{tenantSn}` (`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`app_code`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`)
VALUES ({tenantId},0,'M','官方网站','el-icon-Monitor',110,'','official-site','','','',0,1,0,'','core','core_tenant_official_site',1,1782604800,1782604800);
SET @core_tenant_official_site_id := LAST_INSERT_ID();
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`app_code`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`)
VALUES
({tenantId},@core_tenant_official_site_id,'C','官网配置','',100,'setting.web.official_site/get','official-site','official_website/index','','',0,1,0,'','core','core_tenant_official_site_config',1,1782604800,1782604800);
SET @core_tenant_official_site_config_id := LAST_INSERT_ID();
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`app_code`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`)
VALUES ({tenantId},@core_tenant_official_site_config_id,'A','保存','',0,'setting.web.official_site/save','','','','',0,0,0,'','core','core_tenant_official_site_save',1,1782604800,1782604800);

SET @db_name := DATABASE();
SET @tenant_page_table := 'la_decorate_page_{tenantSn}';
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db_name AND TABLE_NAME=@tenant_page_table AND COLUMN_NAME='template_id')=0, 'ALTER TABLE `la_decorate_page_{tenantSn}` ADD COLUMN `template_id` int unsigned NOT NULL DEFAULT 0 COMMENT ''模板ID'' AFTER `tenant_id`', 'SELECT 1'); PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db_name AND TABLE_NAME=@tenant_page_table AND COLUMN_NAME='terminal')=0, 'ALTER TABLE `la_decorate_page_{tenantSn}` ADD COLUMN `terminal` varchar(20) NOT NULL DEFAULT ''mobile'' COMMENT ''终端 mobile/pc'' AFTER `template_id`', 'SELECT 1'); PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db_name AND TABLE_NAME=@tenant_page_table AND COLUMN_NAME='channel')=0, 'ALTER TABLE `la_decorate_page_{tenantSn}` ADD COLUMN `channel` varchar(20) NOT NULL DEFAULT ''common'' COMMENT ''渠道 common/h5/mp_weixin'' AFTER `terminal`', 'SELECT 1'); PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db_name AND TABLE_NAME=@tenant_page_table AND COLUMN_NAME='page_code')=0, 'ALTER TABLE `la_decorate_page_{tenantSn}` ADD COLUMN `page_code` varchar(64) NOT NULL DEFAULT '''' COMMENT ''页面标识'' AFTER `channel`', 'SELECT 1'); PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db_name AND TABLE_NAME=@tenant_page_table AND COLUMN_NAME='page_type')=0, 'ALTER TABLE `la_decorate_page_{tenantSn}` ADD COLUMN `page_type` varchar(30) NOT NULL DEFAULT ''custom'' COMMENT ''页面类型'' AFTER `page_code`', 'SELECT 1'); PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db_name AND TABLE_NAME=@tenant_page_table AND COLUMN_NAME='route_path')=0, 'ALTER TABLE `la_decorate_page_{tenantSn}` ADD COLUMN `route_path` varchar(255) NOT NULL DEFAULT '''' COMMENT ''页面路径'' AFTER `page_type`', 'SELECT 1'); PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db_name AND TABLE_NAME=@tenant_page_table AND COLUMN_NAME='is_home')=0, 'ALTER TABLE `la_decorate_page_{tenantSn}` ADD COLUMN `is_home` tinyint unsigned NOT NULL DEFAULT 0 COMMENT ''是否首页'' AFTER `route_path`', 'SELECT 1'); PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db_name AND TABLE_NAME=@tenant_page_table AND COLUMN_NAME='is_system')=0, 'ALTER TABLE `la_decorate_page_{tenantSn}` ADD COLUMN `is_system` tinyint unsigned NOT NULL DEFAULT 0 COMMENT ''是否系统页面'' AFTER `is_home`', 'SELECT 1'); PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db_name AND TABLE_NAME=@tenant_page_table AND COLUMN_NAME='status')=0, 'ALTER TABLE `la_decorate_page_{tenantSn}` ADD COLUMN `status` tinyint unsigned NOT NULL DEFAULT 1 COMMENT ''状态'' AFTER `is_system`', 'SELECT 1'); PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db_name AND TABLE_NAME=@tenant_page_table AND COLUMN_NAME='sort')=0, 'ALTER TABLE `la_decorate_page_{tenantSn}` ADD COLUMN `sort` int NOT NULL DEFAULT 0 COMMENT ''排序'' AFTER `status`', 'SELECT 1'); PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db_name AND TABLE_NAME=@tenant_page_table AND COLUMN_NAME='draft_data')=0, 'ALTER TABLE `la_decorate_page_{tenantSn}` ADD COLUMN `draft_data` longtext COMMENT ''草稿数据'' AFTER `meta`', 'SELECT 1'); PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db_name AND TABLE_NAME=@tenant_page_table AND COLUMN_NAME='draft_meta')=0, 'ALTER TABLE `la_decorate_page_{tenantSn}` ADD COLUMN `draft_meta` longtext COMMENT ''草稿页面设置'' AFTER `draft_data`', 'SELECT 1'); PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db_name AND TABLE_NAME=@tenant_page_table AND COLUMN_NAME='published_data')=0, 'ALTER TABLE `la_decorate_page_{tenantSn}` ADD COLUMN `published_data` longtext COMMENT ''发布数据'' AFTER `draft_meta`', 'SELECT 1'); PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db_name AND TABLE_NAME=@tenant_page_table AND COLUMN_NAME='published_meta')=0, 'ALTER TABLE `la_decorate_page_{tenantSn}` ADD COLUMN `published_meta` longtext COMMENT ''发布页面设置'' AFTER `published_data`', 'SELECT 1'); PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db_name AND TABLE_NAME=@tenant_page_table AND COLUMN_NAME='draft_deleted')=0, 'ALTER TABLE `la_decorate_page_{tenantSn}` ADD COLUMN `draft_deleted` tinyint unsigned NOT NULL DEFAULT 0 COMMENT ''草稿待删除'' AFTER `published_meta`', 'SELECT 1'); PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Default is external supplier URLs. Tenant administrators can explicitly
-- enable durable result transfer later without changing the worker contract.
INSERT INTO `la_tenant_config_{tenantSn}` (`tenant_id`,`type`,`name`,`value`,`create_time`,`update_time`)
VALUES ({tenantId},'ai_task','result_transfer_enabled','0',UNIX_TIMESTAMP(),UNIX_TIMESTAMP());

-- 微信开放平台租户菜单：只写菜单，不写入任何真实凭据。
SET NAMES utf8mb4;
SET @wechat_open_tenant_channel_id := (
  SELECT `id` FROM `la_tenant_system_menu_{tenantSn}`
  WHERE `tenant_id`={tenantId} AND (`source_menu_key`='core_tenant_channel_manage' OR `name`='渠道设置') AND `pid`=0
  ORDER BY `id` LIMIT 1
);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`app_code`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`)
SELECT {tenantId},@wechat_open_tenant_channel_id,'M','微信授权','local-icon-weixin',70,'','wechat_auth','','','',0,1,0,'','core','core_tenant_open_platform',1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()
WHERE @wechat_open_tenant_channel_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` WHERE `tenant_id`={tenantId} AND `source_menu_key`='core_tenant_open_platform');
SET @wechat_open_tenant_root_id := (SELECT `id` FROM `la_tenant_system_menu_{tenantSn}` WHERE `tenant_id`={tenantId} AND `source_menu_key`='core_tenant_open_platform' ORDER BY `id` DESC LIMIT 1);
UPDATE `la_tenant_system_menu_{tenantSn}` SET `name`='微信授权', `type`='M', `perms`='', `paths`='wechat_auth', `component`='', `update_time`=UNIX_TIMESTAMP()
WHERE `tenant_id`={tenantId} AND `source_menu_key`='core_tenant_open_platform';
UPDATE `la_tenant_system_menu_{tenantSn}` SET `name`='微信配置', `update_time`=UNIX_TIMESTAMP()
WHERE `tenant_id`={tenantId} AND `perms`='channel.open_setting/getConfig' AND `name`='微信开放平台';
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`app_code`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`)
SELECT {tenantId},@wechat_open_tenant_root_id,'C',x.name,'',x.sort,x.perms,x.path,'channel/open_platform/index','','',0,1,0,'','core',x.key,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()
FROM (SELECT '授权绑定' name,10 sort,'channel.open_platform/authUrl' perms,'open_platform/bind' path,'core_tenant_open_platform_bind' `key` UNION ALL SELECT '账号管理',20,'channel.open_platform/accounts','open_platform/accounts','core_tenant_open_platform_accounts') x
WHERE @wechat_open_tenant_root_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` m WHERE m.`tenant_id`={tenantId} AND m.`source_menu_key`=x.`key`);
UPDATE `la_tenant_system_menu_{tenantSn}` SET `is_show`=0, `is_disable`=1, `update_time`=UNIX_TIMESTAMP()
WHERE `tenant_id`={tenantId} AND (`source_menu_key` IN ('core_tenant_open_platform_official','core_tenant_open_platform_mini','core_tenant_open_platform_authorizations') OR (`source_menu_key` LIKE 'core_tenant_open_%' AND `source_menu_key` NOT IN ('core_tenant_open_platform','core_tenant_open_platform_bind','core_tenant_open_platform_accounts')));

-- 渠道设置统一使用卡片总览，原有配置页保留为卡片内的手动配置入口。
SET @tenant_channel_overview_id := (SELECT `id` FROM `la_tenant_system_menu_{tenantSn}` WHERE `tenant_id`={tenantId} AND `source_menu_key`='core_tenant_channel_overview' ORDER BY `id` DESC LIMIT 1);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`app_code`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`)
SELECT {tenantId},`id`,'C','渠道总览','el-icon-Grid',110,'channel.overview/index','overview','channel/index','','',0,1,0,'','core','core_tenant_channel_overview',1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()
FROM `la_tenant_system_menu_{tenantSn}`
WHERE `tenant_id`={tenantId} AND (`source_menu_key`='core_tenant_channel_manage' OR (`name`='渠道设置' AND `pid`=0))
  AND @tenant_channel_overview_id IS NULL
ORDER BY `id` LIMIT 1;
SET @tenant_channel_overview_id := (SELECT `id` FROM `la_tenant_system_menu_{tenantSn}` WHERE `tenant_id`={tenantId} AND `source_menu_key`='core_tenant_channel_overview' ORDER BY `id` DESC LIMIT 1);
SET @tenant_channel_parent_id := (SELECT `id` FROM `la_tenant_system_menu_{tenantSn}` WHERE `tenant_id`={tenantId} AND (`source_menu_key`='core_tenant_channel_manage' OR (`name`='渠道设置' AND `pid`=0)) ORDER BY `id` LIMIT 1);
UPDATE `la_tenant_system_menu_{tenantSn}` SET `pid`=@tenant_channel_parent_id, `type`='C', `name`='渠道总览', `paths`='overview', `component`='channel/index', `is_show`=1, `is_disable`=0, `update_time`=UNIX_TIMESTAMP()
WHERE `tenant_id`={tenantId} AND `source_menu_key`='core_tenant_channel_overview';
UPDATE `la_tenant_system_menu_{tenantSn}` SET `is_show`=0, `is_disable`=1, `update_time`=UNIX_TIMESTAMP()
WHERE `tenant_id`={tenantId} AND `pid`=@tenant_channel_parent_id AND `id`<>COALESCE(@tenant_channel_overview_id,0);

-- 渠道卡片的隐藏入口页：侧栏仅展示渠道总览。
UPDATE `la_tenant_system_menu_{tenantSn}` SET `selected`='channel/overview', `update_time`=UNIX_TIMESTAMP()
WHERE `tenant_id`={tenantId} AND `component` LIKE 'channel/%';
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`app_code`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`)
SELECT {tenantId},@tenant_channel_overview_id,'C',x.`name`,'',x.`sort`,x.`perms`,x.`paths`,x.`component`,'channel/overview','',0,0,0,'','core',x.`key`,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()
FROM (SELECT '授权入口' `name`,109 `sort`,'channel.open_platform/authUrl' `perms`,'authorize' `paths`,'channel/open_platform/index' `component`,'core_tenant_channel_authorize' `key` UNION ALL SELECT '公号管理',108,'channel.official_account_setting/getConfig','official','channel/open_platform/official','core_tenant_channel_official' UNION ALL SELECT '小程管理',107,'channel.open_platform/versions','miniprogram','channel/open_platform/miniprogram','core_tenant_channel_miniprogram') x
WHERE @tenant_channel_overview_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` menu WHERE menu.`tenant_id`={tenantId} AND menu.`source_menu_key`=x.`key`);
UPDATE `la_tenant_system_menu_{tenantSn}` SET `is_show`=0, `is_disable`=0, `update_time`=UNIX_TIMESTAMP()
WHERE `tenant_id`={tenantId} AND `source_menu_key` LIKE 'core_tenant_open_platform%';

-- 公众号历史管理页使用独立隐藏路由，避免依赖已隐藏的多级父菜单。
UPDATE `la_tenant_system_menu_{tenantSn}`
SET `pid`=@tenant_channel_parent_id,
    `paths`=CASE `component`
      WHEN 'channel/wx_oa/config' THEN 'wx_oa/config'
      WHEN 'channel/wx_oa/menu' THEN 'wx_oa/menu'
      WHEN 'channel/wx_oa/reply/follow_reply' THEN 'wx_oa/reply/follow_reply'
      WHEN 'channel/wx_oa/reply/keyword_reply' THEN 'wx_oa/reply/keyword_reply'
      WHEN 'channel/wx_oa/reply/default_reply' THEN 'wx_oa/reply/default_reply'
      ELSE `paths`
    END,
    `selected`='channel/overview', `is_show`=0, `is_disable`=0, `update_time`=UNIX_TIMESTAMP()
WHERE `tenant_id`={tenantId} AND `component` IN (
  'channel/wx_oa/config','channel/wx_oa/menu',
  'channel/wx_oa/reply/follow_reply','channel/wx_oa/reply/keyword_reply',
  'channel/wx_oa/reply/default_reply'
);

-- 租户用户直接设置会员套餐权限。
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`app_code`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`)
SELECT parent.`tenant_id`, parent.`id`, 'A', '设置套餐', '', 2, 'user.user/setMembership', '', '', '', '', 0, 1, 0, '', 'core', 'core_tenant_consumer_set_membership', 1, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()
FROM `la_tenant_system_menu_{tenantSn}` parent
WHERE parent.`tenant_id`={tenantId} AND parent.`type`='C' AND parent.`paths`='lists' AND parent.`component`='consumer/lists/index'
  AND NOT EXISTS (SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` existing_menu WHERE existing_menu.`tenant_id`=parent.`tenant_id` AND (existing_menu.`source_menu_key`='core_tenant_consumer_set_membership' OR existing_menu.`perms`='user.user/setMembership'));
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`app_code`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`)
SELECT parent.`tenant_id`, parent.`id`, 'A', '套餐列表', '', 3, 'user.user/membershipPlans', '', '', '', '', 0, 1, 0, '', 'core', 'core_tenant_consumer_membership_plans', 1, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()
FROM `la_tenant_system_menu_{tenantSn}` parent
WHERE parent.`tenant_id`={tenantId} AND parent.`type`='C' AND parent.`paths`='lists' AND parent.`component`='consumer/lists/index'
  AND NOT EXISTS (SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` existing_menu WHERE existing_menu.`tenant_id`=parent.`tenant_id` AND (existing_menu.`source_menu_key`='core_tenant_consumer_membership_plans' OR existing_menu.`perms`='user.user/membershipPlans'));

INSERT IGNORE INTO `la_tenant_system_role_menu_{tenantSn}` (`role_id`,`menu_id`)
SELECT role.`id`, menu.`id`
FROM `la_tenant_system_role_{tenantSn}` role
JOIN `la_tenant_system_menu_{tenantSn}` menu ON menu.`tenant_id`=role.`tenant_id`
WHERE role.`tenant_id`={tenantId}
  AND menu.`source_menu_key` IN ('core_tenant_consumer_set_membership','core_tenant_consumer_membership_plans')
  AND (role.`delete_time` IS NULL OR role.`delete_time`=0);

-- Tenant-only Agent navigation; existing installations can also use AppMenuService::syncTenantMenus.
INSERT INTO `la_tenant_system_menu_{tenantSn}` (tenant_id,pid,type,name,icon,sort,perms,paths,component,selected,params,is_cache,is_show,is_disable,app_code,source,source_menu_key,is_core,create_time,update_time)
SELECT parent.tenant_id,parent.id,'C','短剧画布 Agent','',11,'app.aigc_short_drama.config/detail','agent','apps/aigc_short_drama/agent','','',0,1,0,'aigc_short_drama','app','aigc_short_drama_agent',0,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()
FROM `la_tenant_system_menu_{tenantSn}` parent
WHERE parent.app_code='aigc_short_drama' AND parent.source='app' AND parent.source_menu_key='aigc_short_drama'
AND parent.tenant_id={tenantId} AND NOT EXISTS (SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` existing WHERE existing.tenant_id=parent.tenant_id AND existing.app_code='aigc_short_drama' AND existing.source_menu_key='aigc_short_drama_agent');

-- Latest news uses tenant_config; missing configuration receives the reference catalog.
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`app_code`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`)
SELECT {tenantId},p.id,'C','最新动态','el-icon-Film',96,'app.system_default.latest_news/lists','latest-news','latest_news/index','','',0,1,0,'system_default','core','core_tenant_latest_news',1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()
FROM `la_tenant_system_menu_{tenantSn}` p WHERE p.source_menu_key='core_tenant_system_default' AND p.source<>'tenant'
AND NOT EXISTS (SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` n WHERE n.tenant_id=p.tenant_id AND n.source_menu_key='core_tenant_latest_news');
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`app_code`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`)
SELECT {tenantId},p.id,'A','保存','',0,'app.system_default.latest_news/save','','','','',0,0,0,'system_default','core','core_tenant_latest_news_save',1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()
FROM `la_tenant_system_menu_{tenantSn}` p WHERE p.source_menu_key='core_tenant_latest_news' AND p.source<>'tenant'
AND NOT EXISTS (SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` n WHERE n.tenant_id=p.tenant_id AND n.source_menu_key='core_tenant_latest_news_save');

/* IKJF3N: core action permissions for new tenants. */
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`app_code`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`)
SELECT {tenantId},p.id,'A','导出模板','',0,'decorate.template/export','','','','',0,1,0,'','core','core_tenant_decorate_template_export',1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM `la_tenant_system_menu_{tenantSn}` p WHERE p.perms='decorate.template/lists' AND p.source<>'tenant' AND NOT EXISTS (SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` n WHERE n.tenant_id=p.tenant_id AND n.perms='decorate.template/export');

INSERT INTO `la_tenant_system_menu_{tenantSn}` (`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`app_code`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`)
SELECT {tenantId},p.id,'A','导入模板','',0,'decorate.template/import','','','','',0,1,0,'','core','core_tenant_decorate_template_import',1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM `la_tenant_system_menu_{tenantSn}` p WHERE p.perms='decorate.template/lists' AND p.source<>'tenant' AND NOT EXISTS (SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` n WHERE n.tenant_id=p.tenant_id AND n.perms='decorate.template/import');

INSERT INTO `la_tenant_system_menu_{tenantSn}` (`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`app_code`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`)
SELECT {tenantId},p.id,'A','数据源','',0,'decorate.data/sources','','','','',0,1,0,'','core','core_tenant_decorate_data_sources',1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM `la_tenant_system_menu_{tenantSn}` p WHERE p.perms='decorate.template/lists' AND p.source<>'tenant' AND NOT EXISTS (SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` n WHERE n.tenant_id=p.tenant_id AND n.perms='decorate.data/sources');

INSERT INTO `la_tenant_system_menu_{tenantSn}` (`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`app_code`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`)
SELECT {tenantId},p.id,'A','详情','',0,'ai_consumption/detail','','','','',0,0,0,'','core','core_ai_consumption_tenant_detail',1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM `la_tenant_system_menu_{tenantSn}` p WHERE p.perms='ai_consumption/lists' AND p.source<>'tenant' AND NOT EXISTS (SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` n WHERE n.tenant_id=p.tenant_id AND n.perms='ai_consumption/detail');

-- Built-in picture digital human; menus are synchronized by DefaultAppService.
INSERT INTO `la_tenant_app` (`tenant_id`,`app_code`,`version`,`buy_status`,`shelf_status`,`enable_status`,`expire_time`,`create_time`,`update_time`)
VALUES ({tenantId},'aigc_pic_lipsync','1.0.4','paid','on','enabled',0,UNIX_TIMESTAMP(),UNIX_TIMESTAMP())
ON DUPLICATE KEY UPDATE `buy_status`='paid',`shelf_status`='on',`enable_status`='enabled',`expire_time`=0;

-- Independent Agent skill tab, sharing the existing AIGC configuration permission.
UPDATE `la_tenant_system_menu_{tenantSn}` SET sort=50 WHERE app_code='aigc_llm' AND source='app' AND source_menu_key='aigc_llm_config';
INSERT INTO `la_tenant_system_menu_{tenantSn}` (tenant_id,pid,type,name,icon,sort,perms,paths,component,selected,params,is_cache,is_show,is_disable,app_code,source,source_menu_key,is_core,create_time,update_time)
SELECT parent.tenant_id,parent.id,'C','技能配置','',40,'app.aigc_llm.config/detail','skill-config','apps/aigc_llm/skill-config','','',0,1,0,'aigc_llm','app','aigc_llm_skill_config',0,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()
FROM `la_tenant_system_menu_{tenantSn}` parent
WHERE parent.app_code='aigc_llm' AND parent.source='app' AND parent.source_menu_key='aigc_llm'
AND NOT EXISTS (SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` existing WHERE existing.tenant_id=parent.tenant_id AND existing.app_code='aigc_llm' AND existing.source_menu_key='aigc_llm_skill_config');

-- Agent tool inventory uses the existing config read permission.
INSERT INTO `la_tenant_system_menu_{tenantSn}` (tenant_id,pid,type,name,icon,sort,perms,paths,component,selected,params,is_cache,is_show,is_disable,app_code,source,source_menu_key,is_core,create_time,update_time)
SELECT parent.tenant_id,parent.id,'C','工具管理','el-icon-Grid',30,'app.aigc_llm.config/detail','tools','apps/aigc_llm/tools','','',0,1,0,'aigc_llm','app','aigc_llm_tools',0,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()
FROM `la_tenant_system_menu_{tenantSn}` parent
WHERE parent.app_code='aigc_llm' AND parent.source='app' AND parent.source_menu_key='aigc_llm'
AND NOT EXISTS (SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` existing WHERE existing.tenant_id=parent.tenant_id AND existing.app_code='aigc_llm' AND existing.source_menu_key='aigc_llm_tools');

/* OEM_V2: action permissions for new tenants, repeat safe. */
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`app_code`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`) SELECT p.tenant_id,p.id,'A','订单详情','',0,'brand.order/detail','','','','',0,0,0,'','core','core_oem_tenant_brand_order_detail',1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM `la_tenant_system_menu_{tenantSn}` p WHERE p.tenant_id={tenantId} AND p.source_menu_key='core_tenant_brand_order' AND NOT EXISTS(SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` e WHERE e.tenant_id=p.tenant_id AND e.source_menu_key='core_oem_tenant_brand_order_detail');
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`app_code`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`) SELECT p.tenant_id,p.id,'A','审核申请','',0,'brand.order/review','','','','',0,0,0,'','core','core_oem_tenant_brand_order_review',1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM `la_tenant_system_menu_{tenantSn}` p WHERE p.tenant_id={tenantId} AND p.source_menu_key='core_tenant_brand_order' AND NOT EXISTS(SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` e WHERE e.tenant_id=p.tenant_id AND e.source_menu_key='core_oem_tenant_brand_order_review');
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`app_code`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`) SELECT p.tenant_id,p.id,'A','提交平台','',0,'brand.order/submit','','','','',0,0,0,'','core','core_oem_tenant_brand_order_submit',1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM `la_tenant_system_menu_{tenantSn}` p WHERE p.tenant_id={tenantId} AND p.source_menu_key='core_tenant_brand_order' AND NOT EXISTS(SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` e WHERE e.tenant_id=p.tenant_id AND e.source_menu_key='core_oem_tenant_brand_order_submit');
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`app_code`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`) SELECT p.tenant_id,p.id,'A','预占额度','',0,'brand.order/reserve','','','','',0,0,0,'','core','core_oem_tenant_brand_order_reserve',1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM `la_tenant_system_menu_{tenantSn}` p WHERE p.tenant_id={tenantId} AND p.source_menu_key='core_tenant_brand_order' AND NOT EXISTS(SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` e WHERE e.tenant_id=p.tenant_id AND e.source_menu_key='core_oem_tenant_brand_order_reserve');
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`app_code`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`) SELECT p.tenant_id,p.id,'A','退款审核','',0,'brand.order/refundReview','','','','',0,0,0,'','core','core_oem_tenant_brand_order_refundReview',1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM `la_tenant_system_menu_{tenantSn}` p WHERE p.tenant_id={tenantId} AND p.source_menu_key='core_tenant_brand_order' AND NOT EXISTS(SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` e WHERE e.tenant_id=p.tenant_id AND e.source_menu_key='core_oem_tenant_brand_order_refundReview');
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`app_code`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`) SELECT p.tenant_id,p.id,'A','经营统计','',0,'brand.order/statistics','','','','',0,0,0,'','core','core_oem_tenant_brand_order_statistics',1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM `la_tenant_system_menu_{tenantSn}` p WHERE p.tenant_id={tenantId} AND p.source_menu_key='core_tenant_brand_order' AND NOT EXISTS(SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` e WHERE e.tenant_id=p.tenant_id AND e.source_menu_key='core_oem_tenant_brand_order_statistics');
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`app_code`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`) SELECT p.tenant_id,p.id,'A','采购详情','',0,'brand.quota/detail','','','','',0,0,0,'','core','core_oem_tenant_brand_quota_detail',1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM `la_tenant_system_menu_{tenantSn}` p WHERE p.tenant_id={tenantId} AND p.source_menu_key='core_tenant_brand_quota' AND NOT EXISTS(SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` e WHERE e.tenant_id=p.tenant_id AND e.source_menu_key='core_oem_tenant_brand_quota_detail');
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`app_code`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`) SELECT p.tenant_id,p.id,'A','按单采购','',0,'brand.quota/purchaseForOrder','','','','',0,0,0,'','core','core_oem_tenant_brand_quota_purchaseForOrder',1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM `la_tenant_system_menu_{tenantSn}` p WHERE p.tenant_id={tenantId} AND p.source_menu_key='core_tenant_brand_quota' AND NOT EXISTS(SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` e WHERE e.tenant_id=p.tenant_id AND e.source_menu_key='core_oem_tenant_brand_quota_purchaseForOrder');

-- Virtual payment and package promotion menus (new tenant initialization).
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
SELECT {tenantId},p.id,'C','虚拟支付','el-icon-Wallet',80,'finance.virtual_pay/detail','virtual_pay','finance/virtual_pay','','',0,1,0,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()
FROM `la_tenant_system_menu_{tenantSn}` p WHERE p.paths='package' AND p.type='M' AND NOT EXISTS(SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` e WHERE e.perms='finance.virtual_pay/detail');
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`create_time`,`update_time`)
SELECT {tenantId},p.id,'A','保存优惠','',0,'finance.promotion/save','','','','',0,0,0,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()
FROM `la_tenant_system_menu_{tenantSn}` p WHERE p.paths='package' AND p.type='M' AND NOT EXISTS(SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` e WHERE e.perms='finance.promotion/save');

UPDATE `la_tenant_system_menu_{tenantSn}` SET `source`='core',`source_menu_key`='core_tenant_virtual_pay',`is_core`=1 WHERE tenant_id={tenantId} AND perms='finance.virtual_pay/detail';
UPDATE `la_tenant_system_menu_{tenantSn}` SET `source`='core',`source_menu_key`='core_tenant_promotion_save',`is_core`=1 WHERE tenant_id={tenantId} AND perms='finance.promotion/save';
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`tenant_id`,`pid`,`type`,`name`,`perms`,`is_show`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`) SELECT {tenantId},p.id,'A','保存配置','finance.virtual_pay/save',0,'core','core_tenant_virtual_pay_save',1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM `la_tenant_system_menu_{tenantSn}` p WHERE p.tenant_id={tenantId} AND p.perms='finance.virtual_pay/detail' AND NOT EXISTS(SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` e WHERE e.tenant_id={tenantId} AND e.perms='finance.virtual_pay/save');
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`tenant_id`,`pid`,`type`,`name`,`perms`,`is_show`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`) SELECT {tenantId},p.id,'A','绑定道具','finance.virtual_pay/saveProduct',0,'core','core_tenant_virtual_pay_saveProduct',1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM `la_tenant_system_menu_{tenantSn}` p WHERE p.tenant_id={tenantId} AND p.perms='finance.virtual_pay/detail' AND NOT EXISTS(SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` e WHERE e.tenant_id={tenantId} AND e.perms='finance.virtual_pay/saveProduct');
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`tenant_id`,`pid`,`type`,`name`,`perms`,`is_show`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`) SELECT {tenantId},p.id,'A','交易记录','finance.virtual_pay/orders',0,'core','core_tenant_virtual_pay_orders',1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM `la_tenant_system_menu_{tenantSn}` p WHERE p.tenant_id={tenantId} AND p.perms='finance.virtual_pay/detail' AND NOT EXISTS(SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` e WHERE e.tenant_id={tenantId} AND e.perms='finance.virtual_pay/orders');
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`tenant_id`,`pid`,`type`,`name`,`perms`,`is_show`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`) SELECT {tenantId},p.id,'A','重试核对','finance.virtual_pay/retry',0,'core','core_tenant_virtual_pay_retry',1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM `la_tenant_system_menu_{tenantSn}` p WHERE p.tenant_id={tenantId} AND p.perms='finance.virtual_pay/detail' AND NOT EXISTS(SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` e WHERE e.tenant_id={tenantId} AND e.perms='finance.virtual_pay/retry');
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`tenant_id`,`pid`,`type`,`name`,`perms`,`is_show`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`) SELECT {tenantId},p.id,'A','发起退款','finance.virtual_pay/refund',0,'core','core_tenant_virtual_pay_refund',1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM `la_tenant_system_menu_{tenantSn}` p WHERE p.tenant_id={tenantId} AND p.perms='finance.virtual_pay/detail' AND NOT EXISTS(SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` e WHERE e.tenant_id={tenantId} AND e.perms='finance.virtual_pay/refund');
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`tenant_id`,`pid`,`type`,`name`,`perms`,`is_show`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`) SELECT {tenantId},p.id,'A','异常处理','finance.virtual_pay/resolve',0,'core','core_tenant_virtual_pay_resolve',1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM `la_tenant_system_menu_{tenantSn}` p WHERE p.tenant_id={tenantId} AND p.perms='finance.virtual_pay/detail' AND NOT EXISTS(SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` e WHERE e.tenant_id={tenantId} AND e.perms='finance.virtual_pay/resolve');
INSERT INTO `la_tenant_system_menu_{tenantSn}` (`tenant_id`,`pid`,`type`,`name`,`perms`,`is_show`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`) SELECT {tenantId},p.id,'A','优惠详情','finance.promotion/detail',0,'core','core_tenant_promotion_detail',1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM `la_tenant_system_menu_{tenantSn}` p WHERE p.tenant_id={tenantId} AND p.paths='package' AND p.type='M' AND NOT EXISTS(SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` e WHERE e.tenant_id={tenantId} AND e.perms='finance.promotion/detail');

-- Canvas template catalog: directly after Skills (descending menu sort).
INSERT INTO `la_tenant_system_menu_{tenantSn}` (tenant_id,pid,type,name,icon,sort,perms,paths,component,selected,params,is_cache,is_show,is_disable,app_code,source,source_menu_key,is_core,create_time,update_time)
SELECT parent.tenant_id,parent.id,'C','模板管理','',35,'app.aigc_canvas.template/detail','template','apps/aigc_canvas/template','','',0,1,0,'aigc_canvas','app','aigc_canvas_template',0,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()
FROM `la_tenant_system_menu_{tenantSn}` parent WHERE parent.app_code='aigc_canvas' AND parent.source='app' AND parent.source_menu_key='aigc_canvas'
AND NOT EXISTS (SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` existing WHERE existing.tenant_id=parent.tenant_id AND existing.app_code='aigc_canvas' AND existing.source_menu_key='aigc_canvas_template');
INSERT INTO `la_tenant_system_menu_{tenantSn}` (tenant_id,pid,type,name,icon,sort,perms,paths,component,selected,params,is_cache,is_show,is_disable,app_code,source,source_menu_key,is_core,create_time,update_time)
SELECT parent.tenant_id,parent.id,'A','发布模板','',0,'app.aigc_canvas.template/publish','','','','',0,0,0,'aigc_canvas','app','aigc_canvas_template_publish',0,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()
FROM `la_tenant_system_menu_{tenantSn}` parent WHERE parent.app_code='aigc_canvas' AND parent.source='app' AND parent.source_menu_key='aigc_canvas_template'
AND NOT EXISTS (SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` existing WHERE existing.tenant_id=parent.tenant_id AND existing.app_code='aigc_canvas' AND existing.source_menu_key='aigc_canvas_template_publish');

INSERT INTO `la_tenant_system_menu_{tenantSn}` (tenant_id,pid,type,name,icon,sort,perms,paths,component,selected,params,is_cache,is_show,is_disable,create_time,update_time) SELECT p.tenant_id,p.pid,'C','点数预警','el-icon-Bell',5,'notice.point_alert/rules','point-alert','message/point_alert/index','','',0,1,0,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM `la_tenant_system_menu_{tenantSn}` p WHERE p.tenant_id={tenantId} AND p.perms='notice.notice/settingLists' AND NOT EXISTS(SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` e WHERE e.perms='notice.point_alert/rules' AND e.tenant_id=p.tenant_id);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (tenant_id,pid,type,name,icon,sort,perms,paths,component,selected,params,is_cache,is_show,is_disable,create_time,update_time) SELECT p.tenant_id,p.id,'A','点数预警操作','',0,'notice.point_alert/save','','','','',0,0,0,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM `la_tenant_system_menu_{tenantSn}` p WHERE p.tenant_id={tenantId} AND p.perms='notice.point_alert/rules' AND NOT EXISTS(SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` e WHERE e.perms='notice.point_alert/save' AND e.tenant_id=p.tenant_id);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (tenant_id,pid,type,name,icon,sort,perms,paths,component,selected,params,is_cache,is_show,is_disable,create_time,update_time) SELECT p.tenant_id,p.id,'A','点数预警操作','',0,'notice.point_alert/records','','','','',0,0,0,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM `la_tenant_system_menu_{tenantSn}` p WHERE p.tenant_id={tenantId} AND p.perms='notice.point_alert/rules' AND NOT EXISTS(SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` e WHERE e.perms='notice.point_alert/records' AND e.tenant_id=p.tenant_id);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (tenant_id,pid,type,name,icon,sort,perms,paths,component,selected,params,is_cache,is_show,is_disable,create_time,update_time) SELECT p.tenant_id,p.id,'A','点数预警操作','',0,'notice.point_alert/detail','','','','',0,0,0,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM `la_tenant_system_menu_{tenantSn}` p WHERE p.tenant_id={tenantId} AND p.perms='notice.point_alert/rules' AND NOT EXISTS(SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` e WHERE e.perms='notice.point_alert/detail' AND e.tenant_id=p.tenant_id);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (tenant_id,pid,type,name,icon,sort,perms,paths,component,selected,params,is_cache,is_show,is_disable,create_time,update_time) SELECT p.tenant_id,p.id,'A','点数预警操作','',0,'notice.point_alert/preview','','','','',0,0,0,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM `la_tenant_system_menu_{tenantSn}` p WHERE p.tenant_id={tenantId} AND p.perms='notice.point_alert/rules' AND NOT EXISTS(SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` e WHERE e.perms='notice.point_alert/preview' AND e.tenant_id=p.tenant_id);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (tenant_id,pid,type,name,icon,sort,perms,paths,component,selected,params,is_cache,is_show,is_disable,create_time,update_time) SELECT p.tenant_id,p.id,'A','点数预警操作','',0,'notice.point_alert/check','','','','',0,0,0,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM `la_tenant_system_menu_{tenantSn}` p WHERE p.tenant_id={tenantId} AND p.perms='notice.point_alert/rules' AND NOT EXISTS(SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` e WHERE e.perms='notice.point_alert/check' AND e.tenant_id=p.tenant_id);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (tenant_id,pid,type,name,icon,sort,perms,paths,component,selected,params,is_cache,is_show,is_disable,create_time,update_time) SELECT p.tenant_id,p.id,'A','点数预警操作','',0,'notice.point_alert/receiving','','','','',0,0,0,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM `la_tenant_system_menu_{tenantSn}` p WHERE p.tenant_id={tenantId} AND p.perms='notice.point_alert/rules' AND NOT EXISTS(SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` e WHERE e.perms='notice.point_alert/receiving' AND e.tenant_id=p.tenant_id);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (tenant_id,pid,type,name,icon,sort,perms,paths,component,selected,params,is_cache,is_show,is_disable,create_time,update_time) SELECT p.tenant_id,p.id,'A','点数预警操作','',0,'notice.point_alert/saveReceiving','','','','',0,0,0,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM `la_tenant_system_menu_{tenantSn}` p WHERE p.tenant_id={tenantId} AND p.perms='notice.point_alert/rules' AND NOT EXISTS(SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` e WHERE e.perms='notice.point_alert/saveReceiving' AND e.tenant_id=p.tenant_id);
INSERT INTO `la_tenant_system_menu_{tenantSn}` (tenant_id,pid,type,name,icon,sort,perms,paths,component,selected,params,is_cache,is_show,is_disable,create_time,update_time) SELECT p.tenant_id,p.id,'A','点数预警操作','',0,'notice.point_alert/readReceiving','','','','',0,0,0,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM `la_tenant_system_menu_{tenantSn}` p WHERE p.tenant_id={tenantId} AND p.perms='notice.point_alert/rules' AND NOT EXISTS(SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` e WHERE e.perms='notice.point_alert/readReceiving' AND e.tenant_id=p.tenant_id);

-- Redeem cards share the central tenant-scoped tables.
-- Single-use tenant-issued cards. Shared tables are always tenant_id scoped.
CREATE TABLE IF NOT EXISTS `la_redeem_card_batch` (
 `id` bigint unsigned NOT NULL AUTO_INCREMENT, `tenant_id` int unsigned NOT NULL,
 `batch_no` varchar(40) NOT NULL, `name` varchar(60) NOT NULL, `type` varchar(16) NOT NULL,
 `quantity` smallint unsigned NOT NULL, `points` decimal(12,2) NOT NULL DEFAULT 0,
 `plan_id` int unsigned NOT NULL DEFAULT 0, `plan_name` varchar(100) NOT NULL DEFAULT '',
 `duration_months` smallint unsigned NOT NULL DEFAULT 0, `reward_snapshot` longtext NOT NULL,
 `expire_time` int unsigned NOT NULL DEFAULT 0, `status` varchar(16) NOT NULL DEFAULT 'enabled',
 `remark` varchar(255) NOT NULL DEFAULT '', `admin_id` int unsigned NOT NULL DEFAULT 0,
 `create_time` int unsigned NOT NULL DEFAULT 0, `update_time` int unsigned NOT NULL DEFAULT 0,
 PRIMARY KEY (`id`), UNIQUE KEY `batch_no` (`batch_no`), KEY `tenant_list` (`tenant_id`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS `la_redeem_card` (
 `id` bigint unsigned NOT NULL AUTO_INCREMENT, `tenant_id` int unsigned NOT NULL, `batch_id` bigint unsigned NOT NULL,
 `code_hash` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 `code_mask` varchar(40) NOT NULL, `status` varchar(16) NOT NULL DEFAULT 'unused',
 `redeemed_user_id` int unsigned NOT NULL DEFAULT 0, `redeem_time` int unsigned NOT NULL DEFAULT 0,
 `create_time` int unsigned NOT NULL DEFAULT 0, `update_time` int unsigned NOT NULL DEFAULT 0,
 PRIMARY KEY (`id`), UNIQUE KEY `code_hash` (`code_hash`), KEY `tenant_batch` (`tenant_id`,`batch_id`,`id`), KEY `tenant_status` (`tenant_id`,`status`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS `la_redeem_card_record` (
 `id` bigint unsigned NOT NULL AUTO_INCREMENT, `tenant_id` int unsigned NOT NULL, `card_id` bigint unsigned NOT NULL,
 `batch_id` bigint unsigned NOT NULL, `user_id` int unsigned NOT NULL, `code_mask` varchar(40) NOT NULL,
 `type` varchar(16) NOT NULL, `points` decimal(12,2) NOT NULL DEFAULT 0,
 `plan_id` int unsigned NOT NULL DEFAULT 0, `plan_name` varchar(100) NOT NULL DEFAULT '',
 `duration_months` smallint unsigned NOT NULL DEFAULT 0, `member_expire_time` int unsigned NOT NULL DEFAULT 0,
 `source_sn` varchar(100) NOT NULL, `redeem_time` int unsigned NOT NULL,
 PRIMARY KEY (`id`), UNIQUE KEY `single_card` (`card_id`), UNIQUE KEY `source_sn` (`source_sn`),
 KEY `tenant_user` (`tenant_id`,`user_id`,`id`), KEY `tenant_batch` (`tenant_id`,`batch_id`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS `la_redeem_card_attempt` (
 `subject_hash` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, `window_start` int unsigned NOT NULL,
 `attempts` int unsigned NOT NULL DEFAULT 0, `update_time` int unsigned NOT NULL,
 PRIMARY KEY (`subject_hash`), KEY `last_update` (`update_time`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO `la_tenant_system_menu_{tenantSn}` (tenant_id,pid,type,name,icon,sort,perms,paths,component,selected,params,is_cache,is_show,is_disable,app_code,source,source_menu_key,is_core,create_time,update_time) SELECT p.tenant_id,p.id,'C','卡密管理','el-icon-Tickets',90,'finance.redeem_card/lists','redeem_card','finance/redeem_card','','',0,1,0,'','core','core_tenant_redeem_card',1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM `la_tenant_system_menu_{tenantSn}` p WHERE p.paths='finance' AND p.type='M' AND p.tenant_id={tenantId} AND NOT EXISTS(SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` e WHERE e.tenant_id=p.tenant_id AND e.perms='finance.redeem_card/lists');
INSERT INTO `la_tenant_system_menu_{tenantSn}` (tenant_id,pid,type,name,icon,sort,perms,paths,component,selected,params,is_cache,is_show,is_disable,app_code,source,source_menu_key,is_core,create_time,update_time) SELECT p.tenant_id,p.id,'A','生成卡密','',0,'finance.redeem_card/generate','','','','',0,0,0,'','core','core_tenant_redeem_card_generate',1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM `la_tenant_system_menu_{tenantSn}` p WHERE p.perms='finance.redeem_card/lists' AND p.tenant_id={tenantId} AND NOT EXISTS(SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` e WHERE e.tenant_id=p.tenant_id AND e.perms='finance.redeem_card/generate');
INSERT INTO `la_tenant_system_menu_{tenantSn}` (tenant_id,pid,type,name,icon,sort,perms,paths,component,selected,params,is_cache,is_show,is_disable,app_code,source,source_menu_key,is_core,create_time,update_time) SELECT p.tenant_id,p.id,'A','批次列表','',0,'finance.redeem_card/batches','','','','',0,0,0,'','core','core_tenant_redeem_card_batches',1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM `la_tenant_system_menu_{tenantSn}` p WHERE p.perms='finance.redeem_card/lists' AND p.tenant_id={tenantId} AND NOT EXISTS(SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` e WHERE e.tenant_id=p.tenant_id AND e.perms='finance.redeem_card/batches');
INSERT INTO `la_tenant_system_menu_{tenantSn}` (tenant_id,pid,type,name,icon,sort,perms,paths,component,selected,params,is_cache,is_show,is_disable,app_code,source,source_menu_key,is_core,create_time,update_time) SELECT p.tenant_id,p.id,'A','兑换记录','',0,'finance.redeem_card/records','','','','',0,0,0,'','core','core_tenant_redeem_card_records',1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM `la_tenant_system_menu_{tenantSn}` p WHERE p.perms='finance.redeem_card/lists' AND p.tenant_id={tenantId} AND NOT EXISTS(SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` e WHERE e.tenant_id=p.tenant_id AND e.perms='finance.redeem_card/records');
INSERT INTO `la_tenant_system_menu_{tenantSn}` (tenant_id,pid,type,name,icon,sort,perms,paths,component,selected,params,is_cache,is_show,is_disable,app_code,source,source_menu_key,is_core,create_time,update_time) SELECT p.tenant_id,p.id,'A','停用卡密','',0,'finance.redeem_card/disable','','','','',0,0,0,'','core','core_tenant_redeem_card_disable',1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM `la_tenant_system_menu_{tenantSn}` p WHERE p.perms='finance.redeem_card/lists' AND p.tenant_id={tenantId} AND NOT EXISTS(SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` e WHERE e.tenant_id=p.tenant_id AND e.perms='finance.redeem_card/disable');
INSERT INTO `la_tenant_system_menu_{tenantSn}` (tenant_id,pid,type,name,icon,sort,perms,paths,component,selected,params,is_cache,is_show,is_disable,app_code,source,source_menu_key,is_core,create_time,update_time) SELECT p.tenant_id,p.id,'A','权益选项','',0,'finance.redeem_card/options','','','','',0,0,0,'','core','core_tenant_redeem_card_options',1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM `la_tenant_system_menu_{tenantSn}` p WHERE p.perms='finance.redeem_card/lists' AND p.tenant_id={tenantId} AND NOT EXISTS(SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` e WHERE e.tenant_id=p.tenant_id AND e.perms='finance.redeem_card/options');

-- Distribution posters: additive, repeatable, published snapshots are immutable.
CREATE TABLE IF NOT EXISTS `la_distribution_poster_template` (
 `id` int unsigned NOT NULL AUTO_INCREMENT, `tenant_id` int unsigned NOT NULL, `builtin_key` varchar(32) DEFAULT NULL,
 `name` varchar(80) NOT NULL, `sort` int NOT NULL DEFAULT 0, `status` tinyint unsigned NOT NULL DEFAULT 0,
 `revision` int unsigned NOT NULL DEFAULT 1, `published_version` int unsigned NOT NULL DEFAULT 0,
 `draft_json` longtext NOT NULL, `create_time` int unsigned NOT NULL, `update_time` int unsigned NOT NULL,
 `delete_time` int unsigned NOT NULL DEFAULT 0,
 PRIMARY KEY (`id`), UNIQUE KEY `uk_tenant_builtin` (`tenant_id`,`builtin_key`), KEY `idx_tenant_list` (`tenant_id`,`delete_time`,`status`,`sort`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS `la_distribution_poster_version` (
 `id` int unsigned NOT NULL AUTO_INCREMENT, `tenant_id` int unsigned NOT NULL, `template_id` int unsigned NOT NULL,
 `revision` int unsigned NOT NULL, `name` varchar(80) NOT NULL, `layout_json` longtext NOT NULL,
 `admin_id` int unsigned NOT NULL DEFAULT 0, `create_time` int unsigned NOT NULL,
 PRIMARY KEY (`id`), UNIQUE KEY `uk_template_revision` (`template_id`,`revision`), KEY `idx_tenant` (`tenant_id`,`template_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO `la_tenant_system_menu_{tenantSn}` (tenant_id,pid,type,name,icon,sort,perms,paths,component,selected,params,is_cache,is_show,is_disable,app_code,source,source_menu_key,is_core,create_time,update_time)
VALUES ({tenantId},@core_tenant_task_log_id,'C','数据统计','el-icon-TrendCharts',110,'ai_consumption/statistics','statistics','consumer/task/statistics','','',0,1,0,'','core','core_task_statistics_tenant',1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP());

-- The standard tenant bootstrap also synchronizes bundled app menus.
INSERT IGNORE INTO `la_tenant_app` (`tenant_id`,`app_code`,`version`,`buy_status`,`shelf_status`,`enable_status`,`expire_time`,`create_time`,`update_time`) VALUES ({tenantId},'aigc_poster_remake','1.0.1','paid','on','enabled',0,UNIX_TIMESTAMP(),UNIX_TIMESTAMP());
INSERT IGNORE INTO `la_tenant_app` (`tenant_id`,`app_code`,`version`,`buy_status`,`shelf_status`,`enable_status`,`expire_time`,`create_time`,`update_time`) VALUES ({tenantId},'aigc_makeup_restyle','1.0.0','paid','on','enabled',0,UNIX_TIMESTAMP(),UNIX_TIMESTAMP());

INSERT INTO `la_tenant_system_menu_{tenantSn}` (tenant_id,pid,type,name,sort,icon,perms,paths,component,source_menu_key,source,app_code,is_core,is_show,create_time,update_time) SELECT {tenantId},0,'M','AI 幻灯片','94','el-icon-Document','','aigc-ppt','','aigc_ppt_tenant','app','aigc_ppt',0,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` WHERE source_menu_key='aigc_ppt_tenant' AND tenant_id={tenantId} AND app_code='aigc_ppt');
INSERT INTO `la_tenant_system_menu_{tenantSn}` (tenant_id,pid,type,name,sort,icon,perms,paths,component,source_menu_key,source,app_code,is_core,is_show,create_time,update_time) SELECT {tenantId},(SELECT id FROM `la_tenant_system_menu_{tenantSn}` WHERE source_menu_key='aigc_ppt_tenant' AND tenant_id={tenantId} AND app_code='aigc_ppt' LIMIT 1),'C','创作配置','20','','app.aigc_ppt.manage/detail','detail','apps/aigc_ppt/detail','aigc_ppt_tenant_detail','app','aigc_ppt',0,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` WHERE source_menu_key='aigc_ppt_tenant_detail' AND tenant_id={tenantId} AND app_code='aigc_ppt');
INSERT INTO `la_tenant_system_menu_{tenantSn}` (tenant_id,pid,type,name,sort,icon,perms,paths,component,source_menu_key,source,app_code,is_core,is_show,create_time,update_time) SELECT {tenantId},(SELECT id FROM `la_tenant_system_menu_{tenantSn}` WHERE source_menu_key='aigc_ppt_tenant_detail' AND tenant_id={tenantId} AND app_code='aigc_ppt' LIMIT 1),'A','保存配置','10','','app.aigc_ppt.manage/setup','','','aigc_ppt_tenant_setup','app','aigc_ppt',0,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` WHERE source_menu_key='aigc_ppt_tenant_setup' AND tenant_id={tenantId} AND app_code='aigc_ppt');
INSERT INTO `la_tenant_system_menu_{tenantSn}` (tenant_id,pid,type,name,sort,icon,perms,paths,component,source_menu_key,source,app_code,is_core,is_show,create_time,update_time) SELECT {tenantId},(SELECT id FROM `la_tenant_system_menu_{tenantSn}` WHERE source_menu_key='aigc_ppt_tenant_detail' AND tenant_id={tenantId} AND app_code='aigc_ppt' LIMIT 1),'A','查看模型','10','','app.aigc_ppt.manage/models','','','aigc_ppt_tenant_models','app','aigc_ppt',0,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` WHERE source_menu_key='aigc_ppt_tenant_models' AND tenant_id={tenantId} AND app_code='aigc_ppt');
INSERT INTO `la_tenant_system_menu_{tenantSn}` (tenant_id,pid,type,name,sort,icon,perms,paths,component,source_menu_key,source,app_code,is_core,is_show,create_time,update_time) SELECT {tenantId},(SELECT id FROM `la_tenant_system_menu_{tenantSn}` WHERE source_menu_key='aigc_ppt_tenant_detail' AND tenant_id={tenantId} AND app_code='aigc_ppt' LIMIT 1),'A','费用试算','10','','app.aigc_ppt.manage/preview','','','aigc_ppt_tenant_preview','app','aigc_ppt',0,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` WHERE source_menu_key='aigc_ppt_tenant_preview' AND tenant_id={tenantId} AND app_code='aigc_ppt');
INSERT INTO `la_tenant_system_menu_{tenantSn}` (tenant_id,pid,type,name,sort,icon,perms,paths,component,source_menu_key,source,app_code,is_core,is_show,create_time,update_time) SELECT {tenantId},(SELECT id FROM `la_tenant_system_menu_{tenantSn}` WHERE source_menu_key='aigc_ppt_tenant' AND tenant_id={tenantId} AND app_code='aigc_ppt' LIMIT 1),'C','创作记录','10','','app.aigc_ppt.manage/lists','lists','apps/aigc_ppt/lists','aigc_ppt_tenant_lists','app','aigc_ppt',0,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` WHERE source_menu_key='aigc_ppt_tenant_lists' AND tenant_id={tenantId} AND app_code='aigc_ppt');
INSERT INTO `la_tenant_system_menu_{tenantSn}` (tenant_id,pid,type,name,sort,icon,perms,paths,component,source_menu_key,source,app_code,is_core,is_show,create_time,update_time) SELECT {tenantId},(SELECT id FROM `la_tenant_system_menu_{tenantSn}` WHERE source_menu_key='aigc_ppt_tenant_lists' AND tenant_id={tenantId} AND app_code='aigc_ppt' LIMIT 1),'A','查看详情','10','','app.aigc_ppt.manage/record','','','aigc_ppt_tenant_record','app','aigc_ppt',0,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` WHERE source_menu_key='aigc_ppt_tenant_record' AND tenant_id={tenantId} AND app_code='aigc_ppt');

INSERT IGNORE INTO `la_tenant_app` (tenant_id,app_code,version,buy_status,shelf_status,enable_status,expire_time,create_time,update_time) VALUES ({tenantId},'aigc_word','1.0.0','paid','on','enabled',0,UNIX_TIMESTAMP(),UNIX_TIMESTAMP());
INSERT INTO `la_tenant_system_menu_{tenantSn}` (tenant_id,pid,type,name,sort,icon,perms,paths,component,source_menu_key,source,app_code,is_core,is_show,create_time,update_time) SELECT {tenantId},0,'M','AI 文档',93,'el-icon-Document','','aigc-word','','aigc_word_tenant','app','aigc_word',0,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` WHERE source_menu_key='aigc_word_tenant' AND app_code='aigc_word' AND tenant_id={tenantId});
INSERT INTO `la_tenant_system_menu_{tenantSn}` (tenant_id,pid,type,name,sort,icon,perms,paths,component,source_menu_key,source,app_code,is_core,is_show,create_time,update_time) SELECT {tenantId},(SELECT id FROM `la_tenant_system_menu_{tenantSn}` WHERE source_menu_key='aigc_word_tenant' AND app_code='aigc_word' AND tenant_id={tenantId} LIMIT 1),'C','文档模板',30,'','app.aigc_word.manage/templates','templates','apps/aigc_word/templates','aigc_word_tenant_templates','app','aigc_word',0,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` WHERE source_menu_key='aigc_word_tenant_templates' AND app_code='aigc_word' AND tenant_id={tenantId});
INSERT INTO `la_tenant_system_menu_{tenantSn}` (tenant_id,pid,type,name,sort,icon,perms,paths,component,source_menu_key,source,app_code,is_core,is_show,create_time,update_time) SELECT {tenantId},(SELECT id FROM `la_tenant_system_menu_{tenantSn}` WHERE source_menu_key='aigc_word_tenant_templates' AND app_code='aigc_word' AND tenant_id={tenantId} LIMIT 1),'A','上传模板',10,'','app.aigc_word.manage/upload','','','aigc_word_tenant_upload','app','aigc_word',0,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` WHERE source_menu_key='aigc_word_tenant_upload' AND app_code='aigc_word' AND tenant_id={tenantId});
INSERT INTO `la_tenant_system_menu_{tenantSn}` (tenant_id,pid,type,name,sort,icon,perms,paths,component,source_menu_key,source,app_code,is_core,is_show,create_time,update_time) SELECT {tenantId},(SELECT id FROM `la_tenant_system_menu_{tenantSn}` WHERE source_menu_key='aigc_word_tenant_templates' AND app_code='aigc_word' AND tenant_id={tenantId} LIMIT 1),'A','下架模板',10,'','app.aigc_word.manage/withdraw','','','aigc_word_tenant_withdraw','app','aigc_word',0,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` WHERE source_menu_key='aigc_word_tenant_withdraw' AND app_code='aigc_word' AND tenant_id={tenantId});
INSERT INTO `la_tenant_system_menu_{tenantSn}` (tenant_id,pid,type,name,sort,icon,perms,paths,component,source_menu_key,source,app_code,is_core,is_show,create_time,update_time) SELECT {tenantId},(SELECT id FROM `la_tenant_system_menu_{tenantSn}` WHERE source_menu_key='aigc_word_tenant' AND app_code='aigc_word' AND tenant_id={tenantId} LIMIT 1),'C','创作配置',20,'','app.aigc_word.manage/detail','detail','apps/aigc_word/detail','aigc_word_tenant_detail','app','aigc_word',0,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` WHERE source_menu_key='aigc_word_tenant_detail' AND app_code='aigc_word' AND tenant_id={tenantId});
INSERT INTO `la_tenant_system_menu_{tenantSn}` (tenant_id,pid,type,name,sort,icon,perms,paths,component,source_menu_key,source,app_code,is_core,is_show,create_time,update_time) SELECT {tenantId},(SELECT id FROM `la_tenant_system_menu_{tenantSn}` WHERE source_menu_key='aigc_word_tenant_detail' AND app_code='aigc_word' AND tenant_id={tenantId} LIMIT 1),'A','保存配置',10,'','app.aigc_word.manage/setup','','','aigc_word_tenant_setup','app','aigc_word',0,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` WHERE source_menu_key='aigc_word_tenant_setup' AND app_code='aigc_word' AND tenant_id={tenantId});
INSERT INTO `la_tenant_system_menu_{tenantSn}` (tenant_id,pid,type,name,sort,icon,perms,paths,component,source_menu_key,source,app_code,is_core,is_show,create_time,update_time) SELECT {tenantId},(SELECT id FROM `la_tenant_system_menu_{tenantSn}` WHERE source_menu_key='aigc_word_tenant' AND app_code='aigc_word' AND tenant_id={tenantId} LIMIT 1),'C','创作记录',10,'','app.aigc_word.manage/lists','lists','apps/aigc_word/lists','aigc_word_tenant_lists','app','aigc_word',0,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` WHERE source_menu_key='aigc_word_tenant_lists' AND app_code='aigc_word' AND tenant_id={tenantId});

INSERT INTO `la_tenant_system_menu_{tenantSn}` (tenant_id,pid,type,name,sort,icon,perms,paths,component,source_menu_key,source,app_code,is_core,is_show,create_time,update_time) SELECT {tenantId},(SELECT id FROM `la_tenant_system_menu_{tenantSn}` WHERE source_menu_key='aigc_word_tenant_templates' AND app_code='aigc_word' AND tenant_id={tenantId} LIMIT 1),'A','删除模板',10,'','app.aigc_word.manage/remove','','','aigc_word_tenant_remove','app','aigc_word',0,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM DUAL WHERE EXISTS (SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` WHERE source_menu_key='aigc_word_tenant_templates' AND app_code='aigc_word' AND tenant_id={tenantId}) AND NOT EXISTS (SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` WHERE source_menu_key='aigc_word_tenant_remove' AND app_code='aigc_word' AND tenant_id={tenantId});
INSERT INTO `la_tenant_system_menu_{tenantSn}` (tenant_id,pid,type,name,sort,icon,perms,paths,component,source_menu_key,source,app_code,is_core,is_show,create_time,update_time) SELECT {tenantId},(SELECT id FROM `la_tenant_system_menu_{tenantSn}` WHERE source_menu_key='aigc_ppt_tenant' AND app_code='aigc_ppt' AND tenant_id={tenantId} LIMIT 1),'C','幻灯片模板',30,'','app.aigc_ppt.manage/templates','templates','apps/aigc_ppt/templates','aigc_ppt_tenant_templates','app','aigc_ppt',0,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM DUAL WHERE EXISTS (SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` WHERE source_menu_key='aigc_ppt_tenant' AND app_code='aigc_ppt' AND tenant_id={tenantId}) AND NOT EXISTS (SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` WHERE source_menu_key='aigc_ppt_tenant_templates' AND app_code='aigc_ppt' AND tenant_id={tenantId});
INSERT INTO `la_tenant_system_menu_{tenantSn}` (tenant_id,pid,type,name,sort,icon,perms,paths,component,source_menu_key,source,app_code,is_core,is_show,create_time,update_time) SELECT {tenantId},(SELECT id FROM `la_tenant_system_menu_{tenantSn}` WHERE source_menu_key='aigc_ppt_tenant_templates' AND app_code='aigc_ppt' AND tenant_id={tenantId} LIMIT 1),'A','保存模板',10,'','app.aigc_ppt.manage/savetemplate','','','aigc_ppt_tenant_savetemplate','app','aigc_ppt',0,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM DUAL WHERE EXISTS (SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` WHERE source_menu_key='aigc_ppt_tenant_templates' AND app_code='aigc_ppt' AND tenant_id={tenantId}) AND NOT EXISTS (SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` WHERE source_menu_key='aigc_ppt_tenant_savetemplate' AND app_code='aigc_ppt' AND tenant_id={tenantId});
INSERT INTO `la_tenant_system_menu_{tenantSn}` (tenant_id,pid,type,name,sort,icon,perms,paths,component,source_menu_key,source,app_code,is_core,is_show,create_time,update_time) SELECT {tenantId},(SELECT id FROM `la_tenant_system_menu_{tenantSn}` WHERE source_menu_key='aigc_ppt_tenant_templates' AND app_code='aigc_ppt' AND tenant_id={tenantId} LIMIT 1),'A','模板上下架与删除',10,'','app.aigc_ppt.manage/templatestatus','','','aigc_ppt_tenant_templatestatus','app','aigc_ppt',0,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM DUAL WHERE EXISTS (SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` WHERE source_menu_key='aigc_ppt_tenant_templates' AND app_code='aigc_ppt' AND tenant_id={tenantId}) AND NOT EXISTS (SELECT 1 FROM `la_tenant_system_menu_{tenantSn}` WHERE source_menu_key='aigc_ppt_tenant_templatestatus' AND app_code='aigc_ppt' AND tenant_id={tenantId});
