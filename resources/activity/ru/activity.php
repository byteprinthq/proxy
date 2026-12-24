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
            'settings' => 'Изменил настройки веб-доменов: :changed',
            'delete' => 'Удалил домен :name сервера :server',
        ],
    ],
];
