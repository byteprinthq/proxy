<?php

return [
    'server' => [
        'proxy' => [
            'create' => '为 :address 添加了域名 :name',
            'update' => '修改了域名 :name 的 :changed',
            'pause' => '暂停了域名 :name',
            'resume' => '重新启用了域名 :name',
            'moved' => '域名 :name 现指向 :address，原端口已被收回',
            'lost' => '域名 :name 已归另一台证明所有权的服务器',
            'allow' => '允许服务器 :server 使用名称 :name',
            'disallow' => '不再允许服务器 :server 使用名称 :name',
            'delete' => '移除了域名 :name',
        ],
    ],
    'admin' => [
        'proxy' => [
            'cloudflare' => '将 Cloudflare 账户 :name 连接到网站域名',
            'cloudflare-end' => '将 Cloudflare 账户 :name 与网站域名断开',
            'tunnel' => '为节点 :name 创建了 Cloudflare 隧道',
            'tunnel-end' => '移除了节点 :name 的 Cloudflare 隧道',
            'tunnel-key' => '位于 :ip 的机器获取了节点 :name 的隧道密钥',
            'settings' => '修改了网站域名的设置：:changed',
            'delete' => '移除了服务器 :server 的域名 :name',
        ],
    ],
];
