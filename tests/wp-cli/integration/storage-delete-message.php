<?php
/**
 * The admin toast after a file delete reads `message`. A driver may report the
 * delete as a bare `true` (Pro's R2), so the controller must always send one.
 */

if (!class_exists('FcTestStubStorageDriver')) {
    // Extends BaseDriver: LocalDriver::listFiles() is typed array, so it cannot return a WP_Error.
    class FcTestStubStorageDriver extends \FluentCart\App\Services\FileSystem\Drivers\BaseDriver
    {
        public static $result;

        public static $listResult = [];

        public function deleteFile(string $filePath, $bucket = null)
        {
            return static::$result;
        }

        public function listFiles(array $params = [])
        {
            return static::$listResult;
        }

        protected function getDefaultDirPath() {}
        public function uploadFile($localFilePath, $uploadToFilePath, $file, $params = []) {}
        public function downloadFile(string $filePath) {}
        public function getSignedDownloadUrl(string $filePath, $bucket = null, $productDownload = null) {}
        public function getFilePath(string $filePath) {}
        protected function retrieveFileForDownload(string $downloadableFilePath) {}
    }

    class FcTestStubStorage extends \FluentCart\App\Modules\StorageDrivers\Local\Local
    {
        public function __construct() {}

        public function isEnabled(): bool
        {
            return true;
        }

        public function getDriverClass(): string
        {
            return FcTestStubStorageDriver::class;
        }
    }
}

$fcStubDelete = function ($driverResult) {
    FcTestStubStorageDriver::$result = $driverResult;

    $register = function ($drivers) {
        $drivers['stub'] = ['route' => 'stub', 'instance' => new FcTestStubStorage()];
        return $drivers;
    };
    add_filter('fluent_cart/storage/get_global_storage_drivers', $register);

    try {
        $request = new \FluentCart\Framework\Http\Request\Request(
            \FluentCart\App\App::getInstance(),
            ['file_path' => 'a/b.zip', 'driver' => 'stub'],
            []
        );
        $response = (new \FluentCart\App\Http\Controllers\FileUploadController())->deleteFile($request);
    } finally {
        remove_filter('fluent_cart/storage/get_global_storage_drivers', $register);
    }

    return [$response->get_status(), (array) $response->get_data()];
};

$fcStubList = function ($driverResult) {
    FcTestStubStorageDriver::$listResult = $driverResult;

    $register = function ($drivers) {
        $drivers['stub'] = ['route' => 'stub', 'instance' => new FcTestStubStorage()];
        return $drivers;
    };
    add_filter('fluent_cart/storage/get_global_storage_drivers', $register);

    try {
        $request = new \FluentCart\Framework\Http\Request\Request(\FluentCart\App\App::getInstance(), ['driver' => 'stub'], []);
        $response = (new \FluentCart\App\Http\Controllers\FileUploadController())->index($request);
    } finally {
        remove_filter('fluent_cart/storage/get_global_storage_drivers', $register);
    }

    return $response;
};

return [
    [
        'id'            => 'storage-list-error-is-an-error-response',
        'name'          => 'a driver list error sends an error with its message, not an empty file list',
        'kind'          => 'behavior',
        'known_failure' => false,
        'run'           => function () use ($fcStubList) {
            $response = $fcStubList(new \WP_Error('list_failed', 'Loading the file list failed with code: 403'));
            FcTest::assert($response instanceof \WP_REST_Response, 'error response, got ' . wp_json_encode($response));
            $data = (array) $response->get_data();
            FcTest::assert($response->get_status() >= 400, 'error status, got ' . $response->get_status());
            FcTest::assert(($data['message'] ?? '') === 'Loading the file list failed with code: 403', 'message, got ' . wp_json_encode($data));

            $ok = $fcStubList([['name' => 'a.zip']]);
            FcTest::assert(is_array($ok) && ($ok['files'][0]['name'] ?? '') === 'a.zip', 'list passes through, got ' . wp_json_encode($ok));
        },
    ],
    [
        'id'            => 'storage-s3-list-unreachable-has-message',
        'name'          => 'an S3 list that cannot reach the bucket returns the transport error message',
        'kind'          => 'behavior',
        'known_failure' => false,
        'run'           => function () {
            // Every request fails before a response, like a timeout.
            FcTest::useProviderHttpTransport(function () {
                return new \WP_Error('http_request_failed', 'cURL error 28: Operation timed out');
            });

            try {
                $result = \FluentCart\App\Services\FileSystem\Drivers\S3\S3FileList::get('secret', 'key', 'fct-gate-unreachable', 'us-east-1');
            } finally {
                FcTest::clearProviderHttpTransport();
            }

            FcTest::assert(is_wp_error($result), 'error, got ' . wp_json_encode($result));
            FcTest::assert($result->get_error_message() === 'cURL error 28: Operation timed out', 'message, got ' . wp_json_encode($result->get_error_message()));
        },
    ],
    [
        'id'            => 'storage-delete-bare-true-has-message',
        'name'          => 'a driver that returns true still sends the success message',
        'kind'          => 'behavior',
        'known_failure' => false,
        'run'           => function () use ($fcStubDelete) {
            [$status, $data] = $fcStubDelete(true);

            FcTest::assert($status === 200, 'bare true is a success, got ' . $status);
            FcTest::assert(($data['message'] ?? '') === 'File Deleted Successfully', 'message, got ' . wp_json_encode($data));
        },
    ],
    [
        'id'            => 'storage-delete-keeps-driver-keys',
        'name'          => 'a driver message and extra keys pass through; a missing message gets the default',
        'kind'          => 'behavior',
        'known_failure' => false,
        'run'           => function () use ($fcStubDelete) {
            [, $own] = $fcStubDelete(['message' => 'Gone', 'driver' => 'stub']);
            FcTest::assert(($own['message'] ?? '') === 'Gone' && ($own['driver'] ?? '') === 'stub', 'driver payload kept, got ' . wp_json_encode($own));

            [, $bare] = $fcStubDelete(['driver' => 'stub']);
            FcTest::assert(($bare['message'] ?? '') === 'File Deleted Successfully', 'default message, got ' . wp_json_encode($bare));
            FcTest::assert(($bare['driver'] ?? '') === 'stub', 'extra key kept');
        },
    ],
    [
        'id'            => 'storage-delete-false-is-error',
        'name'          => 'a driver that returns false sends an error, not a success',
        'kind'          => 'behavior',
        'known_failure' => false,
        'run'           => function () use ($fcStubDelete) {
            [$status, $data] = $fcStubDelete(false);

            FcTest::assert($status >= 400, 'false is an error, got ' . $status);
            FcTest::assert(($data['message'] ?? '') === 'Failed To Delete File', 'message, got ' . wp_json_encode($data));
        },
    ],
];
