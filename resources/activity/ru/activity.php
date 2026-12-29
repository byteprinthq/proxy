<?php

return [
    'server' => [
        'proxy' => [
            'create' => 'Добавил домен :name для :address',
            'update' => 'Изменил :changed домена :name',
            'pause' => 'Приостановил домен :name',
            'resume' => 'Снова включил домен :name',
            'moved' => 'Домен :name теперь ведёт на :address, прежний порт забрали',
            'lost' => 'Домен :name перешёл к другому серверу, подтвердившему владение',
            'allow' => 'Разрешил имя :name для сервера :server',
            'disallow' => 'Больше не разрешает имя :name для сервера :server',
            'delete' => 'Удалил домен :name',
        ],
    ],
    'admin' => [
        'proxy' => [
            'cloudflare' => 'Подключил аккаунт Cloudflare :name к «Веб-доменам»',
            'cloudflare-end' => 'Отключил аккаунт Cloudflare :name от «Веб-доменов»',
            'tunnel' => 'Создал туннель Cloudflare для узла :name',
            'tunnel-end' => 'Удалил туннель Cloudflare узла :name',
            'tunnel-key' => 'Машина с адресом :ip получила ключ туннеля узла :name',
            'settings' => 'Изменил настройки веб-доменов: :changed',
            'delete' => 'Удалил домен :name сервера :server',
        ],
    ],
];
