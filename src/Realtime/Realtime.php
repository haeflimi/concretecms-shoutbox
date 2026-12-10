<?php

namespace Shoutbox\Realtime;

use Concrete\Core\Application\Application;
use Concrete\Core\Config\Repository\Repository;
use Concrete\Core\Cookie\ResponseCookieJar;
use Concrete\Core\Logging\LoggerFactory;
use Concrete\Core\Notification\Events\MercureService;
use DateTimeImmutable;
use Shoutbox\Event\ShoutboxEvent;
use Shoutbox\Event\ShoutboxTopic;
use Symfony\Component\Mercure\Hub;
use Symfony\Component\Mercure\Jwt\StaticTokenProvider;
use Symfony\Component\Mercure\Update;

defined('C5_EXECUTE') or die('Access Denied.');

/**
 * Mercure for the shoutbox: publishing on the shoutbox topic and giving browsers the right to subscribe.
 *
 * The core's switch and publish URL (/dashboard/system/notification/events) decide whether it is on; the tokens are
 * our own, because the hub (Mercure 1.x) wants RFC 9068 access tokens with "authorization_details" and separate
 * publisher/subscriber keys (application/config/mercure.php), which the core's legacy "mercure" claim cannot do.
 * Same-origin hub: the subscriber token goes into the hub's cookie. Hub on another origin (the dev site talking to
 * the live hub): the browser sends it as "Authorization" header (the hub takes no token in the address).
 */
class Realtime
{
    public const AUTH_COOKIE = 'cookie';
    public const AUTH_HEADER = 'header';

    /** the cookie name hub 1.x reads */
    public const COOKIE_NAME = '__Secure-mercure_access_token';

    /** @var Application */
    protected $app;

    /** @var Repository */
    protected $config;

    public function __construct(Application $app, Repository $config)
    {
        $this->app = $app;
        $this->config = $config;
    }

    public function isEnabled(): bool
    {
        return $this->service()->isEnabled() && $this->hubUrl() !== '' && $this->key('publisher') !== '' && $this->key('subscriber') !== '';
    }

    /** the hub URL the core publishes to; browsers use the same one (as the core's own scripts do) */
    public function hubUrl(): string
    {
        return trim((string) $this->service()->getPublisherUrl());
    }

    public function topic(): string
    {
        return (string) new ShoutboxTopic();
    }

    /**
     * Cookie when the hub shares the site's origin, else the header.
     */
    public function authMode(): string
    {
        $hub = parse_url($this->hubUrl());
        $site = parse_url((string) $this->app->make('site')->getSite()->getSiteCanonicalURL());
        $origin = static fn (array $u): string => strtolower(($u['scheme'] ?? 'http') . '://' . ($u['host'] ?? '') . ':' . ($u['port'] ?? (($u['scheme'] ?? 'http') === 'https' ? 443 : 80)));
        if (!is_array($hub) || !is_array($site) || $origin($hub) === $origin($site)) {
            return self::AUTH_COOKIE;
        }

        return self::AUTH_HEADER;
    }

    public function publish(ShoutboxEvent $event): void
    {
        if (!$this->isEnabled()) {
            return;
        }
        try {
            $jwt = $this->token('publisher', ['publish'], '+5 minutes');
            (new Hub($this->hubUrl(), new StaticTokenProvider($jwt)))->publish($event->getUpdate());
        } catch (\Throwable $e) {
            $this->app->make(LoggerFactory::class)->createLogger('shoutbox')->notice(t('Publishing to the Mercure hub failed: %s', $e->getMessage()));
        }
        // what a public screen shows changed (a shout, a pin, something hidden): tell the screens, without content
        if (in_array($event->getType(), ['message', 'hidden', 'unpinned'], true)) {
            $this->ping('shout');
        }
    }

    /**
     * The topic of the pings: "something changed" for pages that show shoutbox content (or anything else live) to
     * people who may not subscribe to the shoutbox itself, like the public big screens. A ping carries no content:
     * the page fetches what it is allowed to see the way it always does. A token for this topic opens nothing else.
     */
    public function pingTopic(): string
    {
        return $this->topic() . '/ping';
    }

    /**
     * Tell the listening pages that something changed. $what names it ("shout", or whatever another package pings
     * for), so a page can refresh only that part.
     */
    public function ping(string $what): void
    {
        if (!$this->isEnabled()) {
            return;
        }
        try {
            $jwt = $this->token('publisher', ['publish'], '+5 minutes', [['match' => $this->pingTopic()]]);
            (new Hub($this->hubUrl(), new StaticTokenProvider($jwt)))->publish(new Update($this->pingTopic(), (string) json_encode(['type' => 'ping', 'what' => $what]), true));
        } catch (\Throwable $e) {
            $this->app->make(LoggerFactory::class)->createLogger('shoutbox')->notice(t('Publishing to the Mercure hub failed: %s', $e->getMessage()));
        }
    }

    /**
     * What a page needs to listen to the pings: the hub, the topic and a token for that topic alone. Always sent
     * as "Authorization" header by the page (never the hub's cookie, which belongs to the member's shoutbox).
     * Long-lived, because the pages that use it run for hours and it gives access to nothing.
     *
     * @return array{enabled: bool, hubUrl?: string, topic?: string, jwt?: string}
     */
    public function describePing(): array
    {
        if (!$this->isEnabled()) {
            return ['enabled' => false];
        }

        return [
            'enabled' => true,
            'hubUrl' => $this->hubUrl(),
            'topic' => $this->pingTopic(),
            'jwt' => $this->token('subscriber', ['subscribe'], '+12 hours', [['match' => $this->pingTopic()]], 'shoutbox-ping'),
        ];
    }

    /**
     * What the browser needs to subscribe; sets the cookie or hands out the token on the way.
     *
     * @return array<string, mixed>
     */
    public function describe(): array
    {
        if (!$this->isEnabled()) {
            return ['enabled' => false];
        }
        $mode = $this->authMode();
        $sse = ['enabled' => true, 'hubUrl' => $this->hubUrl(), 'topic' => $this->topic(), 'auth' => $mode, 'expiresAt' => $this->expiresAt()->format(DATE_ATOM)];
        if ($mode === self::AUTH_HEADER) {
            $sse['jwt'] = $this->subscriberJwt();
        } else {
            $this->refreshCookie();
        }

        return $sse;
    }

    public function refreshCookie(): void
    {
        $path = (string) (parse_url($this->hubUrl(), PHP_URL_PATH) ?: '/');
        $this->app->make(ResponseCookieJar::class)->addCookie(self::COOKIE_NAME, $this->subscriberJwt(), 0, $path, null, true, true, false, 'Lax');
    }

    public function subscriberJwt(): string
    {
        return $this->token('subscriber', ['subscribe'], (string) ($this->config->get('concrete.notification.mercure.jwt.subscriber.expires_at') ?: '+30 minutes'));
    }

    public function expiresAt(): DateTimeImmutable
    {
        return new DateTimeImmutable((string) ($this->config->get('concrete.notification.mercure.jwt.subscriber.expires_at') ?: '+30 minutes'));
    }

    /**
     * Publisher token for the core's own updates (processes, batches, file thumbnails under
     * <canonical URL>/concrete/events/…): the core signs a legacy "mercure" claim that hub 1.x rejects, so the package
     * hands the core's Hub this one instead (see the controller's on_start). All topics, like the core's own claim:
     * hub 1.1 refuses "match_urlpattern" in tokens. Server side only, never given to a browser.
     */
    public function corePublisherJwt(): string
    {
        return $this->token('publisher', ['publish'], (string) ($this->config->get('concrete.notification.mercure.jwt.publisher.expires_at') ?: '+5 minutes'), [
            ['match' => '*'],
        ], 'concrete');
    }

    /**
     * A Mercure 1.x access token (RFC 9068, HS256), for the shoutbox topic unless other topic selectors are given.
     *
     * @param string[] $actions
     * @param array<int, array<string, string>>|null $topics
     */
    protected function token(string $which, array $actions, string $expires, ?array $topics = null, string $client = 'shoutbox'): string
    {
        $now = time();
        $claims = [
            'iss' => (string) $this->config->get('mercure.hub.issuer'),
            'aud' => (string) ($this->config->get('mercure.hub.audience') ?: $this->hubUrl()),
            'sub' => $client,
            'client_id' => $client,
            'iat' => $now,
            'exp' => (new DateTimeImmutable($expires))->getTimestamp(),
            'jti' => bin2hex(random_bytes(12)),
            'authorization_details' => [[
                'type' => 'https://mercure.rocks/authorization-detail',
                'actions' => $actions,
                'topics' => $topics ?? [['match' => $this->topic()]],
            ]],
        ];
        $b64 = static fn (string $s): string => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        $unsigned = $b64(json_encode(['alg' => 'HS256', 'typ' => 'at+jwt'])) . '.' . $b64(json_encode($claims, JSON_UNESCAPED_SLASHES));

        return $unsigned . '.' . $b64(hash_hmac('sha256', $unsigned, $this->key($which), true));
    }

    protected function key(string $which): string
    {
        return (string) $this->config->get('mercure.hub.' . $which . '_key');
    }

    protected function service(): MercureService
    {
        return $this->app->make(MercureService::class);
    }
}
