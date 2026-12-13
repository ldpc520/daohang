<?php
// 站点配置：按需修改
return [
    'site_name'   => '网站导航',
    'site_desc'   => '常用站点，一处直达',
    // SQLite 数据库文件（相对项目根目录）
    'db_path'     => __DIR__ . '/data/nav.db',
    // 首次初始化时创建的管理员账号（登录后请立即在后台改密码）
    'admin_user'  => 'admin',
    'admin_pass'  => 'admin123',
    // 搜索引擎（顶部搜索框切换用）
    'engines' => [
        'baidu' => ['name' => '百度', 'url' => 'https://www.baidu.com/s?wd='],
        'bing'  => ['name' => '必应', 'url' => 'https://www.bing.com/search?q='],
        'sogou' => ['name' => '搜狗', 'url' => 'https://www.sogou.com/web?query='],
    ],
];
