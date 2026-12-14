<?php
declare(strict_types=1);

/** PIN lookup against the map embedded in The Philatelist's PPC directory. */
final class PhilatelistPpc
{
    private const URL = 'https://thephilatelist.in/ppc/';

    private function __construct(private array $byPin) {}

    public static function load(): self
    {
        // Reuse the same map for state batches and individual edits in this admin session.
        $cache = $_SESSION['atlas_ppc_map'] ?? null;
        if (($cache['expires'] ?? 0) > time()) {
            return new self($cache['byPin']);
        }

        $byPin = self::parseMap(self::download());
        $_SESSION['atlas_ppc_map'] = ['expires' => time() + 1800, 'byPin' => $byPin];
        return new self($byPin);
    }

    private static function download(): string
    {
        $agent = 'PostmarkAtlas/1.0 (PPC coordinate lookup)';
        if (function_exists('curl_init')) {
            $ch = curl_init(self::URL);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => 15,
                CURLOPT_USERAGENT => $agent,
                CURLOPT_ENCODING => '',
                CURLOPT_FAILONERROR => true,
            ]);
            $html = curl_exec($ch);
            $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($status !== 200) $html = false;
        } else {
            $context = stream_context_create(['http' => [
                'user_agent' => $agent, 'timeout' => 15, 'follow_location' => 0,
            ]]);
            $html = @file_get_contents(self::URL, false, $context);
        }

        if (!$html) {
            throw new RuntimeException('Could not reach The Philatelist PPC map. Try again later.');
        }
        return $html;
    }

    public static function parseMap(string $html): array
    {
        $doc = new DOMDocument();
        $doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $map = $doc->getElementById('philatelist-ppc-map');
        // DOM already decodes the HTML entities in this JSON attribute.
        $points = json_decode($map?->getAttribute('data-points') ?? '', true);
        $byPin = [];
        foreach (is_array($points) ? $points : [] as $point) {
            if (!is_array($point) || !in_array($point['status'] ?? 'working', ['working', 'doubtful'], true)) {
                continue;
            }
            $pin = self::text($point['pin'] ?? null);
            $lat = $point['lat'] ?? null;
            $lng = $point['lng'] ?? null;
            // Reject malformed, zeroed or transposed coordinates outside India.
            if (!self::validPin($pin) || !is_numeric($lat) || !is_numeric($lng)
                || $lat < 6 || $lat > 38 || $lng < 68 || $lng > 98) {
                continue;
            }

            $byPin[$pin][] = [
                'lat' => (float) $lat,
                'lng' => (float) $lng,
                'office' => self::text($point['office'] ?? null),
                'name' => self::text($point['name'] ?? null),
                'district' => self::text($point['district'] ?? null),
                'state' => self::text($point['state'] ?? null),
                'approx' => !empty($point['approx']),
                'doubtful' => ($point['status'] ?? '') === 'doubtful',
            ];
        }
        if (!$byPin) {
            throw new RuntimeException('No usable coordinates found on The Philatelist PPC map. Its format may have changed.');
        }
        return $byPin;
    }

    private static function text(mixed $value): string
    {
        return is_string($value) || is_int($value) ? trim((string) $value) : '';
    }

    public static function validPin(mixed $pin): bool
    {
        return preg_match('/^[1-9][0-9]{5}$/D', self::text($pin)) === 1;
    }

    private static function normalize(string $name, bool $office): string
    {
        $name = strtolower(str_replace('.', '', $name));
        if ($office) {
            $name = preg_replace('/^philatelic bureau,?\s+|\s+(?:gpo|ho|so|bo|post office)$/', '', $name);
        }
        return preg_replace('/[^\p{L}\p{N}]+/u', '', $name) ?? '';
    }

    public function lookup(array $location): array
    {
        $pin = self::text($location['pin_code'] ?? null);
        if (!self::validPin($pin)) {
            return ['error' => 'Enter a six-digit PIN code.'];
        }
        $matches = $this->byPin[$pin] ?? [];
        if (!$matches) {
            return ['error' => 'No match for this PIN on The Philatelist PPC map.'];
        }

        // Several cancellations can use one office. Only narrow by names within this PIN.
        $candidates = $matches;
        foreach (['office' => 'post_office', 'name' => 'ppc_name'] as $field => $local) {
            $isOffice = $field === 'office';
            $key = self::normalize(self::text($location[$local] ?? null), $isOffice);
            if ($key === '') continue;
            $named = array_filter($matches, fn($p) => self::normalize($p[$field], $isOffice) === $key);
            if ($named) $candidates = array_intersect_key($candidates, $named);
        }

        $coordinates = array_unique(array_map(fn($p) => $p['lat'] . ',' . $p['lng'], $candidates));
        if (count($coordinates) !== 1) {
            return ['error' => 'Multiple locations share this PIN. Check the post office and PPC name.'];
        }

        $point = reset($candidates);
        $label = implode(', ', array_filter([$point['office'], $point['district'], $point['state']]));
        $label = trim($label . ' ' . $pin);
        $approximate = in_array(true, array_column($candidates, 'approx'), true);
        if ($approximate) $label .= ' (approximate PIN area)';
        if ($point['doubtful']) $label .= ' (PPC unconfirmed)';
        return [
            'lat' => $point['lat'], 'lng' => $point['lng'],
            'display_name' => $label, 'approx' => $approximate,
        ];
    }
}
