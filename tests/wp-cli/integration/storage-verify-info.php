<?php
/**
 * verify-info passes `settings` to an array-typed driver method. A missing or
 * scalar `settings` must reach the driver as [] (a normal 400), not a TypeError.
 */

if (!class_exists('FcTestVerifyStorage')) {
    class FcTestVerifyDriver extends \FluentCart\App\Services\FileSystem\Drivers\Local\LocalDriver
    {
        public function getStorageDriver(): ?\FluentCart\App\Modules\StorageDrivers\BaseStorageDriver
        {
            return new FcTestVerifyStorage();
        }
    }

    class FcTestVerifyStorage extends \FluentCart\App\Modules\StorageDrivers\Local\Local
    {
        public function __construct() {}

        public function isEnabled(): bool
        {
            return true;
        }

        public function getDriverClass(): string
        {
            return FcTestVerifyDriver::class;
        }

        public function verifyConnectInfo(array $data, $args = [])
        {
            return $data ? true : new \WP_Error('missing_keys', 'Keys are required');
        }
    }
}

$fcVerifyInfo = function (array $params) {
    $register = function ($drivers) {
        $drivers['stub'] = ['route' => 'stub', 'instance' => new FcTestVerifyStorage()];
        return $drivers;
    };
    add_filter('fluent_cart/storage/get_global_storage_drivers', $register);

    try {
        $request = new \FluentCart\Framework\Http\Request\Request(\FluentCart\App\App::getInstance(), $params + ['driver' => 'stub'], []);
        $response = (new \FluentCart\App\Http\Controllers\StorageController())
            ->verifyConnectInfo($request, new \FluentCart\App\Hooks\Handlers\GlobalStorageHandler());
    } finally {
        remove_filter('fluent_cart/storage/get_global_storage_drivers', $register);
    }

    return [$response->get_status(), (array) $response->get_data()];
};

return [
    [
        'id'            => 'storage-verify-info-non-array-settings',
        'name'          => 'verify-info with missing or scalar settings is a driver 400, not a fatal',
        'kind'          => 'behavior',
        'known_failure' => false,
        'run'           => function () use ($fcVerifyInfo) {
            foreach ([[], ['settings' => 'x']] as $params) {
                [$status, $data] = $fcVerifyInfo($params);
                FcTest::assert($status === 400, 'driver validation error, got ' . $status . ' ' . wp_json_encode($params));
                FcTest::assert(($data['message'] ?? '') === 'Keys are required', 'driver message, got ' . wp_json_encode($data));
            }
        },
    ],
    [
        'id'            => 'storage-verify-info-array-settings',
        'name'          => 'verify-info with an array of settings still reaches the driver',
        'kind'          => 'behavior',
        'known_failure' => false,
        'run'           => function () use ($fcVerifyInfo) {
            [$status] = $fcVerifyInfo(['settings' => ['x' => 'y']]);
            FcTest::assert($status === 200, 'driver verifies, got ' . $status);
        },
    ],
    [
        'id'            => 'storage-verify-info-s3-odd-input',
        'name'          => 'S3 verify with missing or non-scalar bucket/region/keys does not throw',
        'kind'          => 'behavior',
        'known_failure' => false,
        'run'           => function () {
            // Canned HTTP keeps the real S3 driver off the network.
            FcTest::useProviderHttpTransport(function () {
                return ['headers' => [], 'body' => '', 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => [], 'filename' => null];
            });
            $keys = ['auth_method' => 'db', 'access_key' => 'AKIATEST', 'secret_key' => 'secret'];

            try {
                $cases = [
                    'no bucket'      => $keys,
                    'array bucket'   => $keys + ['bucket' => ['x']],
                    'array region'   => $keys + ['bucket' => 'my-bucket', 'region' => ['x']],
                    'array keys'     => ['auth_method' => 'db', 'access_key' => ['x'], 'secret_key' => ['y']],
                ];
                foreach ($cases as $label => $data) {
                    try {
                        (new \FluentCart\App\Modules\StorageDrivers\S3\S3())->verifyConnectInfo($data);
                    } catch (\Throwable $e) {
                        FcTest::assert(false, $label . ' threw ' . get_class($e) . ': ' . $e->getMessage());
                    }
                }

                $s3 = new \FluentCart\App\Modules\StorageDrivers\S3\S3();
                $badBucket = $s3->verifyConnectInfo($keys + ['bucket' => ['x']]);
                FcTest::assert(is_wp_error($badBucket) && $badBucket->get_error_code() === 'invalid_bucket', 'array bucket is rejected as invalid_bucket');
                $badRegion = $s3->verifyConnectInfo($keys + ['bucket' => 'my-bucket', 'region' => ['x']]);
                FcTest::assert(is_wp_error($badRegion) && $badRegion->get_error_code() === 'invalid_region', 'array region is rejected as invalid_region');
                FcTest::assert(!is_wp_error($s3->verifyConnectInfo($keys)), 'missing bucket stays a credential-only check');
            } finally {
                FcTest::clearProviderHttpTransport();
            }
        },
    ],
];
