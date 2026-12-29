<?php

return [
    'server' => [
        'proxy' => [
            'create' => 'A ajouté le domaine :name pour :address',
            'update' => 'A modifié :changed du domaine :name',
            'pause' => 'A mis en pause le domaine :name',
            'resume' => 'A réactivé le domaine :name',
            'moved' => 'Le domaine :name mène maintenant à :address, son port lui a été retiré',
            'lost' => 'Le domaine :name est passé à un autre serveur qui a prouvé le posséder',
            'allow' => 'A autorisé le nom :name pour le serveur :server',
            'disallow' => 'N’autorise plus le nom :name pour le serveur :server',
            'delete' => 'A retiré le domaine :name',
        ],
    ],
    'admin' => [
        'proxy' => [
            'cloudflare' => 'A connecté le compte Cloudflare :name à Domaines web',
            'cloudflare-end' => 'A déconnecté le compte Cloudflare :name de Domaines web',
            'tunnel' => 'A créé un tunnel Cloudflare pour le nœud :name',
            'tunnel-end' => 'A supprimé le tunnel Cloudflare du nœud :name',
            'tunnel-key' => 'Une machine à l’adresse :ip a reçu la clé du tunnel du nœud :name',
            'settings' => 'A modifié les réglages de Domaines web : :changed',
            'delete' => 'A retiré le domaine :name du serveur :server',
        ],
    ],
];
