<?php

return [
    'status' => [
        '0' => 'draft',
        '1' => 'active',
        '2' => 'partially_dispensed',
        '3' => 'fully_dispensed',
        '4' => 'expired',
        '5' => 'nulled',
    ],
    'status_keys' => [
        'draft' => '0',
        'active' => '1',
        'partially_dispensed' => '2',
        'fully_dispensed' => '3',
        'expired' => '4',
        'nulled' => '5',
    ],
    // colocar dias en orden descendente, para que el primer match sea el que se tome
    'expiration_days' => [
        'default' => 30,
        'Antibiotico' => 7,
        'Ansiolitico' => 0,
    ],
    // Configuración de firma digital
    'signature' => [
        // Permitir certificado institucional de respaldo solo si se habilita explícitamente por entorno
        'allow_fallback_certificate' => (bool) env('ALLOW_FALLBACK_CERTIFICATE', false),
        // Certificado institucional de respaldo gestionado dinámicamente en storage privado
        'default_certificate' => [
            'path' => 'pki/fallback/certificate.pem',
            'key_path' => 'pki/fallback/private.key',
        ],
        // Time Stamping Authority (TSA)
        'tsa' => [
            'enabled' => env('TSA_ENABLED', false),
            'url' => env('TSA_URL', 'https://timestamp.digicert.com'),
            // Hash algorithm: 'sha256', 'sha384', 'sha512'
            'hash_algorithm' => env('TSA_HASH_ALGORITHM', 'sha256'),
        ],
    ],
    // Configuración de certificados X.509
    'certificate' => [
        // Ruta personalizada del archivo openssl.cnf (opcional)
        'openssl_conf' => env('OPENSSL_CONF', null),
        // Clave dedicada para derivar passphrases de llaves privadas PKI (aislada de APP_KEY)
        'pki_passphrase_key' => env('PKI_PASSPHRASE_KEY'),
        // Días de validez del certificado
        'validity_days' => (int) env('CERTIFICATE_VALIDITY_DAYS', 365),
        // Días antes de expirar para refrescar automáticamente
        'refresh_days_before_expiry' => (int) env('CERTIFICATE_REFRESH_DAYS_BEFORE_EXPIRY', 5),
    ],
    // Requiere aprobación administrativa de credenciales médicas antes de emitir recetas firmadas
    'require_medic_approval' => (bool) env('REQUIRE_MEDIC_APPROVAL', false),
];
