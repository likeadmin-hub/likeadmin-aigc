<?php
namespace app\common\service;

/** OEM landing page defaults. */
class OfficialSiteOemTemplate
{
    private const CLIENTS = [
        2 => ['title'=>'制作广泛传播的混合现实营销作品', 'description'=>'混合现实营销',
            'legacy'=>['description'=>'ESPN · Vertex CGI']],
        5 => ['title'=>'时尚广告创意制作', 'description'=>'创意策划',
            'legacy'=>['title'=>'麦当娜和杜嘉班纳的创意总监', 'description'=>'Dolce & Gabbana · Sasha Kasiuha']],
        1 => ['title'=>'影视内容制作工作室', 'description'=>'影视制作',
            'legacy'=>['title'=>'为 Netflix 和 Hulu 创作的制作工作室', 'description'=>'Boxel Studio']],
        6 => ['title'=>'服饰广告制作工作室', 'description'=>'商业广告',
            'legacy'=>['title'=>'为 Lacoste 和 SuperStep 创作的制作工作室', 'description'=>'Lacoste · Sinecera']],
        3 => ['title'=>'专注于体育和娱乐的 AI 工作室', 'description'=>'体育与娱乐',
            'legacy'=>['description'=>'One of One']],
        4 => ['title'=>'韩国领先的创意工作室', 'description'=>'视觉创意',
            'legacy'=>['description'=>'AdQUA']],
    ];

    public static function upgradeClientCopy(array $cards, array &$translations): array
    {
        $changes = [];
        foreach (self::CLIENTS as $client) {
            foreach ($client['legacy'] as $field => $old) {
                $changes[$field][$old] = $client[$field];
            }
        }
        // Older editors also saved the card title as its default tab label.
        $changes['tab_label'] = $changes['title'];
        foreach ($cards as &$card) {
            if (!is_array($card)) continue;
            foreach ($changes as $field => $replacements) {
                $old = $card[$field] ?? null;
                if (!is_string($old) || !isset($replacements[$old])) continue;
                $new = $replacements[$old];
                // Translations are keyed by source text. Keep both tenant phrases
                // when moving the key would merge two different custom translations.
                foreach (['en', 'zh-TW'] as $locale) {
                    if (isset($translations[$locale][$old], $translations[$locale][$new])
                        && $translations[$locale][$old] !== $translations[$locale][$new]) continue 2;
                }
                $card[$field] = $new;
                foreach (['en', 'zh-TW'] as $locale) {
                    if (isset($translations[$locale][$old])) $translations[$locale][$new] = $translations[$locale][$old];
                }
            }
        }
        return $cards;
    }

    public static function modules(): array
    {
        $artwork = [
            'fortune-logo.png' => 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/3b38ec643cf940169a64668ea349ac382dc630cd9595e528e24786938f38158b.png',
            'logo-primary-1.webp' => 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/d337f7c5823d09c661cf6c282f4956ccadd16ec88ae3e269d73be5230093a857.webp',
            'logo-primary-2.webp' => 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/0459117fef7c69513d09f41e3b8e96756250df5b8a9f258585e54fe679f8d2e4.webp',
            'logo-primary-3.webp' => 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/889e9fed059b988e8ba4cbdc073654aa45c19f0fe7e4302a525e938cc071cab0.webp',
            'logo-primary-4.webp' => 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/2aa3d96a4c2e32aeecfe4714be9227a26cd3cf42b0f40bc4cf9152b2e504f5ec.webp',
            'logo-primary-5.webp' => 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/84b67b757d4e066734ad1f96e85cb9736179a9c871953d302ecded1c2101d841.webp',
            'logo-primary-6.webp' => 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/2819f27966604303a11ae1dfef2f6579c528d21890d22e801a0dd2d5f3e3da4d.webp',
            'logo-secondary-2.webp' => 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/5a31e469e4675f7798ec296ea5caf60cf91af3e1cb335972b5b443c3506b4012.webp',
            'logo-secondary-3.webp' => 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/440b63040285a9868e0ff59db2b767215982c6c782602eff152fb333b4becf1f.webp',
            'logo-secondary-4.webp' => 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/5f45ee7e5f313651f8456b56b2814074037cc4acbca47d88bbfe1266c6953c6a.webp',
            'logo-secondary-5.webp' => 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/fdf6c19f17ba333a6500ee474b75eb4645c9cd8d92d8b2f5f57da7a5291e9992.webp',
            'logo-secondary-6.webp' => 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/a1d1788d8e8a3811da9e8ec8fdadbf26327d9e448e6274eafedd72b161507ccf.webp',
        ];
        $asset = static fn($name) => $artwork[$name];
        $block = static fn($key, $title, $description = '') => ['key'=>$key, 'enabled'=>1, 'sort'=>0, 'title'=>$title, 'description'=>$description, 'cards'=>[]];
        $features = [
            [1, '多模型创作', '多模型生图与视频创作', '通过系统已配置的生图与视频通道，使用文字或参考素材发起创作，查看生成结果。', 'image'],
            [2, 'AI 商品图', '为商品制作场景展示图', '上传商品图片，选择场景分类与模板，生成适合电商展示的商品图。', 'image'],
            [3, 'AI 短剧', '从故事设定到分集制作', '整理故事设定与大纲，生成分段剧本，管理人物和分镜，推进分集制作。', 'image'],
            [4, '数字人', '让数字人表达你的内容', '结合人物形象、音频和口播内容，使用对口型或全驱动数字人工具制作视频。', 'image'],
            [5, '画布智能助手', '在画布中协作完成创作', '通过无限画布内的 Agent 与 Skills，辅助文本、图像和视频创作，连接不同创作节点。', 'image'],
            [6, '无限画布', '用节点连接素材与创作流程', '在无限画布中组织素材、对话、生图与视频节点，逐步搭建自己的创作流程。', 'image'],
            [7, '短剧角色', '管理短剧人物与参考形象', '在短剧项目中管理角色设定与参考形象，为分镜和后续制作提供人物素材。', 'image'],
            [8, 'AI 视频剪辑', '组织素材并生成剪辑视频', '使用真人口播混剪、素材混剪和新闻体视频剪辑工具，完成不同场景的视频制作。', 'image'],
            [9, 'AI 音乐', '从歌词与灵感开始音乐创作', '生成歌词与音乐，使用参考音频探索不同声音效果，并导出创作结果。', 'image'],
        ];
        return [
            array_merge($block('oem_hero', "专为企业打造的\nAI原生创意套件", ''), [
                'eyebrow'=>'OEM贴牌', 'media'=>'', 'media_type'=>'video', 'poster'=>'',
                'icon_url'=>'', 'badge'=>$asset('fortune-logo.png'),
            ]),
            array_merge($block('oem_intro', '专为现代创意企业量身打造', '获取平台个性化演示，查看真实用例，了解领先企业如何将制作时间缩短 90%，同时在每份内容上节省数千美元。'), ['button_text'=>'联系销售', 'button_link'=>'/official/oem#oem-packages']),
            array_merge($block('oem_benefits', "用你的品牌，\n开启 AI 创作生意。", '把 AI 创作能力带给你的客户。从品牌展示到客户管理，拥有自己的站点与后台，让创作者、工作室和服务团队专注经营。'), [
                'eyebrow'=>'你的品牌，你的 AI 业务',
                'footnote'=>'应用权益与服务周期以所选套餐为准，AI 创作按实际计费规则消耗资源。',
                'cards'=>[
                    ['title'=>'让客户记住你的品牌', 'description'=>'配置品牌名称、标识和官网内容，打造自己的创作入口。开通即有专属访问地址，也支持后续绑定自定义域名。', 'icon'=>'edit', 'tab_label'=>'专属品牌'],
                    ['title'=>'把创作能力变成服务', 'description'=>'按所选套餐获得对应应用权益，将 AI 创作能力融入你的内容服务与客户业务，省去从零搭建的过程。', 'icon'=>'grid', 'tab_label'=>'应用权益'],
                    ['title'=>'用自己的后台经营', 'description'=>'获得独立站点与管理员账号，在自己的后台管理用户、内容和运营配置，让品牌与客户服务形成完整体验。', 'icon'=>'manage', 'tab_label'=>'独立经营'],
                    ['title'=>'按业务节奏选择与续期', 'description'=>'选择适合当前阶段的套餐与服务周期。业务持续开展时，可为已有站点续期，继续经营熟悉的品牌入口。', 'icon'=>'renew', 'tab_label'=>'灵活续期'],
                ],
            ]),
            array_merge($block('oem_clients', '已有行业领先企业加入'), ['eyebrow'=>'企业客户', 'cards'=>array_map(static fn($id, $client) => [
                'title'=>$client['title'], 'description'=>$client['description'], 'media'=>'', 'media_type'=>'image',
                'icon_url'=>$asset('logo-primary-'.$id.'.webp'),
                'secondary_icon_url'=>$id===1?'':$asset('logo-secondary-'.$id.'.webp'),
            ], array_keys(self::CLIENTS), self::CLIENTS)]),
            array_merge($block('oem_features', '创意能力'), ['cards'=>array_map(static function($row) use ($asset) {
                return ['tab_label'=>$row[1], 'title'=>$row[2], 'description'=>$row[3], 'preview_layout'=>$row[4],
                    'media'=>'', 'media_type'=>'image',
                    'background_media'=>'', 'background_media_type'=>'image',
                    'preview_media'=>'', 'preview_poster'=>'', 'preview_media_type'=>'video',
                    'icon_url'=>'',
                ];
            }, $features)]),
            array_merge($block('oem_packages', '选择适合您的贴牌套餐', '以您的品牌开启 AI 创作业务。'), ['eyebrow'=>'OEM PACKAGES', 'button_text'=>'立即开通']),
        ];
    }
}
