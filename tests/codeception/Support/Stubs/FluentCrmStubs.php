<?php
/**
 * A stand-in for FluentCRM's `FluentCrmApi('contacts')`.
 *
 * The disposable test install never loads FluentCRM, so the FluentCRM feed
 * tests declare `FluentCrmApi()` once (guarded) and read back the contact
 * data the feed sent through FluentCrmContactsStub::$lastData.
 */

namespace {
    if (!class_exists('FluentCrmContactsStub', false)) {
        class FluentCrmContactsStub
        {
            /** @var array|null last data passed to createOrUpdate() */
            public static $lastData = null;

            /** @var bool|null last $forceUpdate passed to createOrUpdate() */
            public static $lastForceUpdate = null;

            /** @var string|null status of the existing contact; null means no contact yet */
            public static $existingStatus = null;

            /** @var int double opt-in emails sent */
            public static $optinEmails = 0;

            public static function reset(): void
            {
                self::$lastData = null;
                self::$lastForceUpdate = null;
                self::$existingStatus = null;
                self::$optinEmails = 0;
            }

            public function createOrUpdate($data, $forceUpdate = false)
            {
                self::$lastData = $data;
                self::$lastForceUpdate = $forceUpdate;

                // Like FluentCRM 3.1.9+: an update without force keeps a subscribed or suppressed status.
                $status = $data['status'] ?? null;
                if (!$forceUpdate && in_array(self::$existingStatus, ['subscribed', 'unsubscribed', 'bounced', 'complained', 'spammed'], true)) {
                    $status = self::$existingStatus;
                }

                return new FluentCrmContactStub($status ?? self::$existingStatus ?? 'subscribed');
            }

            public function getContact($email)
            {
                return self::$existingStatus ? new FluentCrmContactStub(self::$existingStatus) : null;
            }
        }
    }

    if (!class_exists('FluentCrmContactStub', false)) {
        class FluentCrmContactStub
        {
            public $id = 1;

            public $status;

            public function __construct($status)
            {
                $this->status = $status;
            }

            public function sendDoubleOptinEmail()
            {
                FluentCrmContactsStub::$optinEmails++;
            }
        }
    }

    if (!function_exists('fluentcrm_strict_statues')) {
        function fluentcrm_strict_statues()
        {
            return ['unsubscribed', 'bounced', 'complained', 'spammed'];
        }
    }

    if (!function_exists('FluentCrmApi')) {
        function FluentCrmApi($key = '')
        {
            return new FluentCrmContactsStub();
        }
    }
}

namespace FluentCrm\App\Models {
    if (!class_exists(SubscriberNote::class, false)) {
        class SubscriberNote
        {
            /** @var array|null last data passed to create() */
            public static $lastData = null;

            public static function create($data)
            {
                self::$lastData = $data;

                return (object)$data;
            }
        }
    }
}
