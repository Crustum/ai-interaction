<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Test\Unit\Transport\GitLab;

/**
 * GitLab webhook secret and signing token coverage.
 */
final class GitLabVerificationTest extends GitLabTransportTestCase
{
    public function testVerifiesTheSecretTokenWithATimingSafeComparison(): void
    {
        $client = $this->newClient(['webhookSecret' => 'shh']);

        self::assertTrue($client->verify('{}', '', '', '', 'shh'));
        self::assertFalse($client->verify('{}', '', '', '', 'nope'));
        self::assertFalse($client->verify('{}', '', '', '', ''));
    }

    public function testRejectsWebhooksWhenNoSecretIsConfigured(): void
    {
        self::assertFalse($this->newClient()->verify('{}', '', '', '', 'shh'));
    }

    public function testVerifiesTheSigningTokenOverIdTimestampAndBody(): void
    {
        $signing = 'whsec_' . base64_encode('test-signing-key-32-bytes-long!!');
        $client = $this->newClient(['signingToken' => $signing]);
        $body = '{"object_kind":"note"}';
        $id = 'msg-1';
        $timestamp = (string)time();
        $key = base64_decode(substr($signing, 6), true);

        if (!is_string($key)) {
            self::fail('Signing key must decode.');
        }
        $signature = 'v1,' . base64_encode(hash_hmac('sha256', $id . '.' . $timestamp . '.' . $body, $key, true));

        self::assertTrue($client->verify($body, $id, $timestamp, $signature, ''));
        self::assertFalse($client->verify($body, $id, $timestamp, 'v1,invalid', ''));
        self::assertFalse($client->verify($body, $id, (string)(time() - 600), $signature, ''));
    }

    public function testPrefersSigningOverSecretWhenBothArePresent(): void
    {
        $signing = 'whsec_' . base64_encode('test-signing-key-32-bytes-long!!');
        $client = $this->newClient(['signingToken' => $signing, 'webhookSecret' => 'shh']);

        self::assertFalse($client->verify('{}', 'id-1', (string)time(), 'v1,invalid', 'shh'));

        // A missing signature must not fall back to the secret token either.
        self::assertFalse($client->verify('{}', 'id-1', (string)time(), '', 'shh'));
    }
}
