<?php

namespace Tests\Integration\Services;

use FluentCart\Api\Resource\CustomerResource;
use FluentCart\App\Services\CustomerIdentity\EmailClaimService;
use FluentCart\App\Services\CustomerIdentity\EmailVerificationService;
use lucatume\WPBrowser\TestCase\WPTestCase;
use Tests\Support\Factory\CustomerFactory;
use Tests\Support\Factory\OrderFactory;
use Tests\Support\Factory\WPUserFactory;
use Tests\Support\Traits\BuildsEmailClaims;
use Tests\Support\Traits\RequiresEmailVerification;

/**
 * fluent/user_email_verified is shared by the Fluent plugins. Each plugin keeps its
 * own unverified state; the one that proves an inbox announces it, and the others
 * clear theirs for that address.
 */
class UserEmailVerifiedHookTest extends WPTestCase
{
    use BuildsEmailClaims;
    use RequiresEmailVerification;

    /** @var array payloads announced during the test */
    private $announced = [];

    /** @var callable */
    private $listener;

    protected function setUp(): void
    {
        parent::setUp();
        $this->requireEmailVerification();
        $this->configurePortalPage();
        $this->captureMail();
        CustomerResource::resetCurrentCustomerRuntimeCache();

        $this->announced = [];
        $this->listener = function ($data) {
            $this->announced[] = $data;
        };
        add_action('fluent/user_email_verified', $this->listener, 1, 1);
    }

    protected function tearDown(): void
    {
        // Only this test's listener: FluentCart's own must stay for the next test.
        remove_action('fluent/user_email_verified', $this->listener, 1);
        $this->releaseMail();
        wp_set_current_user(0);
        $_GET = [];
        $_POST = [];
        CustomerResource::resetCurrentCustomerRuntimeCache();
        $this->restoreEmailVerificationDefault();
        parent::tearDown();
    }

    /** An account whose holder changed the email with no inbox check, signed in. */
    private function userWithUnprovenEmail(string $from, string $to): int
    {
        $userId = WPUserFactory::create(['user_email' => $from]);
        (new CustomerFactory())->createForUser($userId);
        wp_set_current_user($userId);
        wp_update_user(['ID' => $userId, 'user_email' => $to]);
        CustomerResource::resetCurrentCustomerRuntimeCache();
        $this->forgetCapturedMail();
        $this->assertTrue(EmailVerificationService::isRequired($userId), 'Fixture: the changed inbox must require proof.');

        return $userId;
    }

    private function proof(int $userId, string $email, string $source = 'fluent-crm'): array
    {
        return ['user_id' => $userId, 'email' => $email, 'source' => $source, 'method' => 'email_click'];
    }

    private function isGated(int $userId): bool
    {
        CustomerResource::resetCurrentCustomerRuntimeCache();

        return EmailVerificationService::isRequired($userId);
    }

    public function test_a_confirmed_claim_link_announces_the_proven_account_email_once(): void
    {
        $customer = (new CustomerFactory())->createWithUser();
        $guest = (new CustomerFactory())->create(['email' => $customer->email, 'user_id' => null]);
        (new OrderFactory())->create(['customer_id' => $guest->id]);
        wp_set_current_user($customer->user_id);
        $token = $this->issueClaimAndGetToken();
        $this->assertSame([], $this->announced, 'Mailing the link proves nothing yet.');

        $this->assertSame('confirmed', EmailClaimService::confirm($token));

        $this->assertSame([[
            'user_id' => (int) $customer->user_id,
            'email'   => get_userdata($customer->user_id)->user_email,
            'source'  => 'fluent-cart',
            'method'  => 'claim_link',
        ]], $this->announced, 'The opened link is announced once, for the account and its address.');

        $this->assertSame('stale', EmailClaimService::confirm($token));
        $this->assertSame('invalid', EmailClaimService::confirm('not-a-token'));
        $this->assertCount(1, $this->announced, 'A link that confirms nothing announces nothing.');
    }

    public function test_the_claim_is_announced_after_the_verified_state_is_stored(): void
    {
        $userId = $this->userWithUnprovenEmail('hook-order-before@example.com', 'hook-order-after@example.com');
        $seenUnverified = null;
        $probe = function ($data) use (&$seenUnverified) {
            wp_cache_delete((int) $data['user_id'], 'user_meta');
            $seenUnverified = EmailVerificationService::isUnverified((int) $data['user_id']);
        };
        add_action('fluent/user_email_verified', $probe, 5, 1);

        try {
            $this->assertSame('confirmed', EmailClaimService::confirm($this->issueClaimAndGetToken()));
        } finally {
            remove_action('fluent/user_email_verified', $probe, 5);
        }

        $this->assertFalse($seenUnverified, 'A listener must already read the account as verified.');
    }

    public function test_a_listener_that_throws_does_not_fail_a_committed_claim(): void
    {
        $userId = $this->userWithUnprovenEmail('hook-throw-before@example.com', 'hook-throw-after@example.com');
        $thrower = function () {
            throw new \RuntimeException('a broken listener in another plugin');
        };
        add_action('fluent/user_email_verified', $thrower, 5, 1);

        try {
            $status = EmailClaimService::confirm($this->issueClaimAndGetToken());
        } finally {
            remove_action('fluent/user_email_verified', $thrower, 5);
        }

        $this->assertSame('confirmed', $status, 'The claim result must not depend on another plugin.');
        $this->assertFalse($this->isGated($userId), 'The committed proof must stand.');
    }

    public function test_a_proof_from_another_plugin_opens_the_portal_only_for_the_account_email(): void
    {
        $userId = $this->userWithUnprovenEmail('hook-before@example.com', 'hook-after@example.com');

        do_action('fluent/user_email_verified', $this->proof($userId, 'hook-before@example.com'));
        $this->assertTrue($this->isGated($userId), 'Proof of another address must leave the account gated.');

        do_action('fluent/user_email_verified', $this->proof($userId, 'HOOK-AFTER@example.com'));
        $this->assertFalse($this->isGated($userId), 'Proof of the account email, in any letter case, must restore access.');

        $this->assertCount(2, $this->announced, 'The listener must not announce the proof again.');
    }

    public function test_the_listener_ignores_its_own_source_and_malformed_payloads(): void
    {
        $userId = $this->userWithUnprovenEmail('hook-own-before@example.com', 'hook-own-after@example.com');

        do_action('fluent/user_email_verified', $this->proof($userId, 'hook-own-after@example.com', 'fluent-cart'));
        $this->assertTrue($this->isGated($userId), 'FluentCart must not act on its own announcement.');

        do_action('fluent/user_email_verified', 'not-an-array');
        do_action('fluent/user_email_verified', ['email' => 'hook-own-after@example.com']);
        do_action('fluent/user_email_verified', ['user_id' => 999999999, 'email' => 'hook-own-after@example.com']);
        do_action('fluent/user_email_verified', ['user_id' => $userId, 'email' => ['hook-own-after@example.com']]);
        $this->assertTrue($this->isGated($userId), 'A payload that names no user and address must change nothing.');
    }
}
