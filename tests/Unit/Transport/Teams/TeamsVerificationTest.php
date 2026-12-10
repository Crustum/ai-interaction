<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Test\Unit\Transport\Teams;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Teams verification coverage.
 *
 * Ports upstream Feature/Drivers/Teams/VerificationTest. The bearer JWT
 * verifies against the Bot Framework OpenID keys with issuer, audience,
 * lifetime, channel endorsement, service URL, and tenant checks.
 */
final class TeamsVerificationTest extends TeamsTransportTestCase
{
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->teamsFake();
    }

    public function testAcceptsATokenSignedByTheBotFrameworkForThisBot(): void
    {
        self::assertTrue($this->client->verify(self::teamsToken(), $this->transportPayload('teams/personal_message')));
    }

    public function testAcceptsTheLowercaseServiceUrlClaimTeamsSends(): void
    {
        $token = self::teamsToken(['serviceUrl' => null, 'serviceurl' => 'https://smba.trafficmanager.net/amer/']);

        self::assertTrue($this->client->verify($token, $this->transportPayload('teams/personal_message')));
    }

    public function testCachesTheBotFrameworkSigningKeys(): void
    {
        $payload = $this->transportPayload('teams/personal_message');

        $this->client->verify(self::teamsToken(), $payload);
        $this->client->verify(self::teamsToken(), $payload);

        self::assertCount(1, collection($this->openIdRequests())->filter(fn($request): bool => str_contains((string)$request->getUri(), '/keys'))->toList());
    }

    public function testRefetchesTheSigningKeysOnceWhenMicrosoftRotatesToANewKey(): void
    {
        $payload = $this->transportPayload('teams/personal_message');

        self::assertTrue($this->client->verify(self::teamsToken(), $payload));

        openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]), $other);
        $this->keys = [['kid' => 'key-2', 'x5c' => [self::signingCertificate()], 'endorsements' => ['msteams']]];
        $this->refreshKeysFake();

        self::assertTrue($this->client->verify(self::teamsToken(headers: ['kid' => 'key-2']), $payload));
        self::assertFalse($this->client->verify(self::teamsToken(headers: ['kid' => 'unknown']), $payload));
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function invalidClaims(): array
    {
        return [
            'issuer' => [['iss' => 'https://example.com']],
            'audience' => [['aud' => 'another-app']],
            'expired' => [['exp' => time() - 600]],
            'not yet valid' => [['nbf' => time() + 600]],
            'service url' => [['serviceUrl' => 'https://evil.example.com/']],
        ];
    }

    /**
     * @param array<string, mixed> $claims Claim overrides
     */
    #[DataProvider('invalidClaims')]
    public function testRejectsTokensWithTheWrongIssuerAudienceExpiryOrServiceUrl(array $claims): void
    {
        self::assertFalse($this->client->verify(self::teamsToken($claims), $this->transportPayload('teams/personal_message')));
    }

    public function testRejectsTokensSignedByAnUnknownKey(): void
    {
        openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]), $other);

        self::assertFalse($this->client->verify(self::teamsToken(privateKey: $other), $this->transportPayload('teams/personal_message')));
        self::assertFalse($this->client->verify(self::teamsToken(headers: ['kid' => 'missing']), $this->transportPayload('teams/personal_message')));
    }

    public function testRejectsTokensThatAreNotRs256OrNotAJwt(): void
    {
        self::assertFalse($this->client->verify(self::teamsToken(headers: ['alg' => 'none']), $this->transportPayload('teams/personal_message')));
        self::assertFalse($this->client->verify('not-a-token', $this->transportPayload('teams/personal_message')));
        self::assertFalse($this->client->verify('a.b.c', $this->transportPayload('teams/personal_message')));
        self::assertFalse($this->client->verify('', $this->transportPayload('teams/personal_message')));
    }

    public function testRejectsKeysThatAreNotEndorsedForTheActivityChannel(): void
    {
        $this->keys = [['kid' => 'key-1', 'x5c' => [self::signingCertificate()], 'endorsements' => ['webchat']]];
        $this->refreshKeysFake();

        self::assertFalse($this->client->verify(self::teamsToken(), $this->transportPayload('teams/personal_message')));
    }

    public function testRejectsActivitiesFromChannelsOtherThanTeams(): void
    {
        $payload = $this->transportPayload('teams/personal_message');
        $payload['channelId'] = 'webchat';

        self::assertFalse($this->client->verify(self::teamsToken(), $payload));
    }

    public function testRejectsActivitiesFromAnotherTenant(): void
    {
        $payload = $this->transportPayload('teams/personal_message');
        $payload['conversation']['tenantId'] = 'tenant-2';
        $payload['channelData']['tenant']['id'] = 'tenant-2';

        self::assertFalse($this->client->verify(self::teamsToken(), $payload));
    }

    public function testAcceptsAnyTenantWhenTheBotIsMultiTenant(): void
    {
        $client = $this->newClient(['tenantId' => '']);

        $payload = $this->transportPayload('teams/personal_message');
        $payload['conversation']['tenantId'] = 'tenant-2';

        self::assertTrue($client->verify(self::teamsToken(), $payload));
    }

    public function testRejectsEveryWebhookWhenNoClientIdIsConfigured(): void
    {
        $client = $this->newClient(['clientId' => '']);

        self::assertFalse($client->verify(self::teamsToken(), $this->transportPayload('teams/personal_message')));
    }

    public function testParserDelegatesVerificationToTheClient(): void
    {
        $payload = $this->transportPayload('teams/personal_message');

        self::assertTrue($this->parser->verify(self::teamsToken(), $payload));
        self::assertFalse($this->parser->verify(self::teamsToken(['aud' => 'nope']), $payload));
    }
}
