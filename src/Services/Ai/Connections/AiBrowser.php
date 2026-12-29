<?php

namespace Templite\Cms\Services\Ai\Connections;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Symfony\Component\HttpFoundation\Cookie as BrowserCookie;
use Templite\Cms\Models\Manager;

final readonly class AiBrowser
{
    public const COOKIE = 'templite_ai';

    public function __construct(private Request $request, private RunGrants $grants) {}

    public function check(Manager $manager): void
    {
        if (! $this->request->attributes->get('sanctum') || ! $this->request->hasSession()
            || ! $manager->is(auth('manager')->user()) || ! $manager->is_active || ! $manager->hasPermission('ai.use')) {
            throw new ConnectionError('ACCESS_DENIED');
        }

        $session = $this->request->session();
        $owner = AccountApi::installation().'|'.$manager->id;
        if ($session->get('templite_ai.owner') !== $owner) {
            $this->logout();
            $session->put('templite_ai', ['owner' => $owner, 'device' => bin2hex(random_bytes(24))]);
        }
        if ($this->personalId() !== null && $this->personalToken() === null) {
            $this->forgetPersonal();
        } elseif ($this->personalId() === null && $this->request->cookies->has(self::COOKIE)) {
            $this->writeCookie('', 1);
        }
    }

    public function device(): string
    {
        return $this->request->session()->get('templite_ai.device') ?? throw new ConnectionError('ACCESS_DENIED');
    }

    public function personalId(): ?string
    {
        return $this->request->session()->get('templite_ai.personal.id');
    }

    public function personalToken(): ?string
    {
        $value = $this->request->cookies->get(self::COOKIE);
        $personal = $this->request->session()->get('templite_ai.personal');
        if (! is_string($value) || ! $personal || $personal['expires'] <= now()->timestamp) {
            return null;
        }
        $prefix = $this->device().'|'.$personal['id'].'|';
        $token = substr($value, strlen($prefix));

        return str_starts_with($value, $prefix) && AccountApi::validToken($token) ? $token : null;
    }

    public function remember(string $id, #[\SensitiveParameter] string $token, int $expires, bool $pending): void
    {
        $expires = min($expires, now()->addDays(30)->timestamp);
        $this->request->session()->put('templite_ai.personal', compact('id', 'expires', 'pending'));
        $this->writeCookie($this->device().'|'.$id.'|'.$token, $expires);
    }

    public function forgetPersonal(): void
    {
        if ($id = $this->personalId()) {
            $this->deselect($id);
            $this->grants->stop(['connection_id' => $id, 'device' => $this->device()]);
        }
        $this->request->session()->forget('templite_ai.personal');
        $this->writeCookie('', 1);
    }

    public function deselect(string $id): void
    {
        if ($this->request->session()->get('templite_ai.payer') === $id) {
            $this->request->session()->forget('templite_ai.payer');
        }
    }

    public function logout(): void
    {
        if (! $this->request->hasSession()) {
            return;
        }
        $session = $this->request->session();
        if ($device = $session->get('templite_ai.device')) {
            $this->grants->stop(['device' => $device]);
        }
        $session->forget('templite_ai');
        $this->writeCookie('', 1);
    }

    public static function path(Request $request): string
    {
        $base = $request->getBasePath() ?: parse_url(config('app.url'), PHP_URL_PATH);

        return rtrim((string) $base, '/').'/api/cms/ai';
    }

    private function writeCookie(#[\SensitiveParameter] string $value, int $expires): void
    {
        // Явный null исключает SESSION_DOMAIN. Шифрование выполняет Sanctum через EncryptCookies.
        Cookie::queue(new BrowserCookie(self::COOKIE, $value, $expires, self::path($this->request),
            null, $this->request->isSecure() || str_starts_with(config('app.url'), 'https://'), true, false, 'lax'));
    }
}
