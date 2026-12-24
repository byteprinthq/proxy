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
            'settings' => '修改了网站域名的设置：:changed',
            'delete' => '移除了服务器 :server 的域名 :name',
        ],
    ],
];
