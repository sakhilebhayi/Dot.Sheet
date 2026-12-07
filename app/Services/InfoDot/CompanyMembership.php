<?php

namespace App\Services\InfoDot;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Asks InfoDot whether a person is still a member of a company, and in what role (R-1).
 *
 * The same server-to-server read as CompanyEntitlement (`GET {infodot}/api/ecosystem/companies/{uuid}/platforms`, this
 * platform's own secret), with `member={person's InfoDot uuid}`. InfoDot answers `member: {role}` or `member: null`.
 * An InfoDot that does not know the question leaves `member` out: that, and any failure, is UNKNOWN, and an UNKNOWN
 * answer never changes anyone's access. A clear answer is kept for one minute per person and company.
 */
class CompanyMembership
{
    public const MEMBER = 'member';

    public const NOT_MEMBER = 'not_member';

    public const UNKNOWN = 'unknown';

    private const ANSWER_SECONDS = 60;

    /**
     * @return array{state: string, role: string|null}
     */
    public function of(string $companyUuid, string $personUuid): array
    {
        $key = 'infodot:membership:'.$this->platform().':'.$companyUuid.':'.$personUuid;

        try {
            $cached = Cache::get($key);
            if (is_array($cached) && in_array($cached['state'] ?? null, [self::MEMBER, self::NOT_MEMBER], true)) {
                return ['state' => $cached['state'], 'role' => is_string($cached['role'] ?? null) ? $cached['role'] : null];
            }
        } catch (Throwable) {
            // No cache: ask.
        }

        $answer = $this->ask($companyUuid, $personUuid);

        if ($answer['state'] !== self::UNKNOWN) {
            try {
                Cache::put($key, $answer, self::ANSWER_SECONDS);
            } catch (Throwable) {
                // Asked again next time.
            }
        }

        return $answer;
    }

    /** Drop the remembered answer for one person and company, so the next question goes to InfoDot (R-81: an event said it changed). */
    public function forget(string $companyUuid, string $personUuid): void
    {
        try {
            Cache::forget('infodot:membership:'.$this->platform().':'.$companyUuid.':'.$personUuid);
        } catch (Throwable) {
            // Nothing remembered, or no cache: the answer runs out within a minute anyway.
        }
    }

    private function platform(): string
    {
        return (string) config('ecosystem.infodot.platform', 'sheet');
    }

    private function url(string $companyUuid): ?string
    {
        $base = (string) config('ecosystem.infodot.companies_url', '');

        if ($base === '') {
            $redeem = (string) config('ecosystem.infodot.redeem_url', '');
            $base = str_ends_with($redeem, '/redeem') ? substr($redeem, 0, -strlen('/redeem')).'/companies' : '';
        }

        return $base === '' ? null : rtrim($base, '/').'/'.rawurlencode($companyUuid).'/platforms';
    }

    /**
     * @return array{state: string, role: string|null}
     */
    private function ask(string $companyUuid, string $personUuid): array
    {
        $bearer = (string) config('ecosystem.infodot.secret', '');
        $url = $this->url($companyUuid);

        if ($bearer === '' || $url === null) {
            return $this->unknown('not configured');
        }

        try {
            $response = Http::withToken($bearer)
                ->withHeaders(['X-Dot-Platform' => $this->platform()])
                ->acceptJson()
                ->connectTimeout(2)
                ->timeout(max(1, (int) config('ecosystem.infodot.entitlement_timeout', 3)))
                ->get($url, ['platform' => $this->platform(), 'member' => $personUuid]);
        } catch (Throwable $e) {
            return $this->unknown('unreachable ('.class_basename($e).')');
        }

        $body = $response->successful() ? $response->json() : null;

        if (! is_array($body) || ($body['company']['uuid'] ?? null) !== $companyUuid || ! array_key_exists('member', $body)) {
            return $this->unknown($response->successful() ? 'no membership in the answer' : 'status '.$response->status());
        }

        if ($body['member'] === null) {
            return ['state' => self::NOT_MEMBER, 'role' => null];
        }

        if (! is_array($body['member']) || ! is_string($body['member']['role'] ?? null)) {
            return $this->unknown('unexpected body');
        }

        return ['state' => self::MEMBER, 'role' => $body['member']['role']];
    }

    /**
     * @return array{state: string, role: null}
     */
    private function unknown(string $why): array
    {
        Log::info('InfoDot membership check gave no answer; access is left as it is.', ['platform' => $this->platform(), 'reason' => $why]);

        return ['state' => self::UNKNOWN, 'role' => null];
    }
}
