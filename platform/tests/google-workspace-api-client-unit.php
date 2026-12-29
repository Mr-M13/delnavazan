<?php
/** Exact Meet/Calendar REST paths used by organizer provisioning. */
namespace Delnavazan\Platform\Core\Application {
    final class IntegrationSecretService {
        public function open(int $connectionId, string $purpose, object|array $credential): string {
            $credential = (array) $credential;
            return json_encode(array('access_token' => 'token-' . (int) ($credential['id'] ?? $connectionId)));
        }
    }
}
namespace Delnavazan\Platform\Integrations\GoogleWorkspace {
    final class GoogleWorkspaceRepository {
        public ?object $connection = null;
        public function __construct() {
            $this->connection = (object) array(
                'id' => 1, 'uid' => str_repeat('A', 26), 'connection_state' => 'connected',
                'identity_state' => 'verified', 'identity_digest' => str_repeat('a', 64),
            );
        }
        public function activeConnection(bool $lock = false): ?object { return $this->connection; }
        public function credential(int $connectionId, bool $lock = false): ?object { return (object) array('id' => $connectionId, 'valid_until_utc' => null); }
    }
    final class GoogleWorkspaceOAuthService {
        public function __construct(mixed ...$args) {}
        public function refreshConnection(int $connectionId): void {}
    }
}
namespace {
    function wp_json_encode(mixed $value, int $flags = 0): string|false { return json_encode($value, $flags); }

    require_once dirname(__DIR__) . '/src/Integrations/GoogleWorkspace/GoogleWorkspaceClassroomRule.php';
    require_once dirname(__DIR__) . '/src/Integrations/GoogleWorkspace/GoogleWorkspaceApiClient.php';

    use Delnavazan\Platform\Integrations\GoogleWorkspace\GoogleWorkspaceApiClient;
    use Delnavazan\Platform\Integrations\GoogleWorkspace\GoogleWorkspaceOAuthService;
    use Delnavazan\Platform\Integrations\GoogleWorkspace\GoogleWorkspaceRepository;
    use Delnavazan\Platform\Core\Application\IntegrationSecretService;

    $assert = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
    $requests = array();
    $transport = static function (string $method, string $uri, array $headers, ?string $body) use (&$requests): array {
        $requests[] = compact('method', 'uri', 'headers', 'body');
        return array('status' => 200, 'body' => array('name' => 'spaces/AppSpace_123', 'meetingUri' => 'https://meet.google.com/abc-defg-hij', 'meetingCode' => 'abc-defg-hij'), 'raw' => '{}');
    };
    $client = new GoogleWorkspaceApiClient(new GoogleWorkspaceRepository(), new IntegrationSecretService(), new GoogleWorkspaceOAuthService(), $transport);

    $created = $client->createSpace();
    $assert($requests[0]['method'] === 'POST' && $requests[0]['uri'] === 'https://meet.googleapis.com/v2/spaces', 'spaces.create must POST /v2/spaces.');
    $assert($requests[0]['body'] === '{}', 'spaces.create with no configuration must send an empty JSON object body.');
    $bindingA = 'meet-organizer-authority:' . str_repeat('A', 26) . ':' . str_repeat('a', 64);
    $bindingB = 'meet-organizer-authority:' . str_repeat('B', 26) . ':' . str_repeat('b', 64);
    $assert(($created['organizer_binding_reference'] ?? null) === $bindingA, 'A successful provider response must carry the exact creating connection binding.');

    // A-to-B swap while the create request is in flight: the response provenance stays A even
    // though B is active by the time the caller seals it.
    $repoRace = new GoogleWorkspaceRepository();
    $connectionB = (object) array(
        'id' => 2, 'uid' => str_repeat('B', 26), 'connection_state' => 'connected',
        'identity_state' => 'verified', 'identity_digest' => str_repeat('b', 64),
    );
    $raceHeaders = array();
    $raceTransport = static function (string $method, string $uri, array $headers, ?string $body) use ($repoRace, $connectionB, &$raceHeaders): array {
        $raceHeaders[] = $headers;
        $repoRace->connection = $connectionB;
        return array('status' => 200, 'body' => array('name' => 'spaces/AppSpace_123', 'meetingUri' => 'https://meet.google.com/abc-defg-hij', 'meetingCode' => 'abc-defg-hij'), 'raw' => '{}');
    };
    $raceClient = new GoogleWorkspaceApiClient($repoRace, new IntegrationSecretService(), new GoogleWorkspaceOAuthService(), $raceTransport);
    $raceCreated = $raceClient->createSpace();
    $assert(($raceHeaders[0]['Authorization'] ?? '') === 'Bearer token-1', 'The create request must use the credential of connection A.');
    $assert($repoRace->connection === $connectionB, 'The race fixture must switch the active connection to B after the request.');
    $assert(($raceCreated['organizer_binding_reference'] ?? null) === $bindingA, 'Response provenance must stay with connection A after an A-to-B active swap.');

    // 401 retry: the retry re-selects B and the successful response carries B provenance.
    $repoRetry = new GoogleWorkspaceRepository();
    $retryHeaders = array();
    $retryTransport = static function (string $method, string $uri, array $headers, ?string $body) use ($repoRetry, $connectionB, &$retryHeaders): array {
        $retryHeaders[] = $headers;
        if (count($retryHeaders) === 1) {
            $repoRetry->connection = $connectionB;
            return array('status' => 401, 'body' => array('error' => array('status' => 'UNAUTHENTICATED')), 'raw' => '');
        }
        return array('status' => 200, 'body' => array('name' => 'spaces/AppSpace_123', 'meetingUri' => 'https://meet.google.com/abc-defg-hij', 'meetingCode' => 'abc-defg-hij'), 'raw' => '{}');
    };
    $retryClient = new GoogleWorkspaceApiClient($repoRetry, new IntegrationSecretService(), new GoogleWorkspaceOAuthService(), $retryTransport);
    $retried = $retryClient->createSpace();
    $assert(count($retryHeaders) === 2, 'A 401 response must trigger exactly one retry.');
    $assert(($retryHeaders[0]['Authorization'] ?? '') === 'Bearer token-1' && ($retryHeaders[1]['Authorization'] ?? '') === 'Bearer token-2', 'The 401 retry must use the newly selected connection B credential.');
    $assert(($retried['organizer_binding_reference'] ?? null) === $bindingB, 'The successful 401 retry response must carry connection B provenance.');

    $requests = array();
    $client->getSpace('spaces/AppSpace_123');
    $assert($requests[0]['uri'] === 'https://meet.googleapis.com/v2/spaces/AppSpace_123', 'A full space resource name must resolve to /v2/spaces/{space}, not an encoded slash.');
    $client->getSpace('abc-defg-hij');
    $assert($requests[1]['uri'] === 'https://meet.googleapis.com/v2/spaces/abc-defg-hij', 'The meeting-code alias must resolve to the documented path.');

    $requests = array();
    $client->createMember('spaces/AppSpace_123', 'teacher@example.test', 'COHOST');
    $assert($requests[0]['uri'] === 'https://meet.googleapis.com/v2/spaces/AppSpace_123/members', 'Member creation must use the exact spaces/{space} parent.');
    $assert(json_decode((string) $requests[0]['body'], true) === array('email' => 'teacher@example.test', 'role' => 'COHOST'), 'Member creation must send the normalized teacher and COHOST role.');

    $requests = array();
    $client->patchSpace('spaces/AppSpace_123', array('config' => array('moderation' => 'ON')), 'config.moderation');
    $assert($requests[0]['method'] === 'PATCH' && $requests[0]['uri'] === 'https://meet.googleapis.com/v2/spaces/AppSpace_123?updateMask=config.moderation', 'Space configuration must PATCH the exact resource name.');

    echo "Google Workspace API client unit passed\n";
}
