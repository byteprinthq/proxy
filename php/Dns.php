<?php

declare(strict_types=1);

namespace WebDomains;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Asks two sides: the name servers of the domain, which know a change at once, and an ordinary resolver, which may still remember the old answer.
 * The difference is what people call "not spread yet".
 */
final readonly class Dns
{
    private const array TYPES = ['A' => 1, 'NS' => 2, 'CNAME' => 5, 'TXT' => 16, 'AAAA' => 28, 'CAA' => 257];

    /** https://www.cloudflare.com/ips/, as long as Cloudflare itself was not asked or did not answer. */
    private const array CLOUDFLARE = [
        '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18', '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
        '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22', '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
    ];

    private string $resolver;

    public function __construct(Rules $rules)
    {
        $typed = (string) $rules->get('resolver');
        $this->resolver = $typed !== '' ? $typed : (preg_match('/^\s*nameserver\s+([0-9a-f.:]+)/mi', (string) @file_get_contents('/etc/resolv.conf'), $found) ? $found[1] : '1.1.1.1');
    }

    /**
     * Does this name lead to the node?
     *
     * right; missing: no record; wrong: elsewhere; extra: here, but also elsewhere; cdn: to a proxy such as Cloudflare; spreading: changed, but not known
     * everywhere; unknown: no answer; no_place: the owner has not said where the node is.
     *
     * @param  list<string>  $wanted
     * @return array{verdict: string, found: list<string>, sure: bool} sure: the name servers of the domain said so themselves
     */
    public function look(string $host, array $wanted): array
    {
        if ($wanted === []) {
            return ['verdict' => 'no_place', 'found' => [], 'sure' => false];
        }
        $source = $this->fromSource($host);
        $common = $this->addresses($host);
        $now = $source ?? $common;
        if ($now === null) {
            return ['verdict' => 'unknown', 'found' => [], 'sure' => false];
        }
        $verdict = self::judge($now, $wanted);
        if ($verdict === 'right' && $common !== null && self::judge($common, $wanted) !== 'right') {
            return ['verdict' => 'spreading', 'found' => array_values(array_diff($common, $wanted)), 'sure' => true];
        }

        return ['verdict' => $verdict, 'found' => array_slice($verdict === 'extra' ? array_values(array_diff($now, $wanted)) : $now, 0, 8), 'sure' => $source !== null];
    }

    /**
     * @param  list<string>  $found
     * @param  list<string>  $wanted
     */
    public static function judge(array $found, array $wanted): string
    {
        $wrong = array_diff($found, $wanted);

        return match (true) {
            $found === [] => 'missing',
            $wrong === [] => 'right',
            array_any($wrong, fn (string $one): bool => self::isCloudflare($one)) => 'cdn',
            count($wrong) < count($found) => 'extra',
            default => 'wrong',
        };
    }

    /**
     * Do all names beside this one lead to the node, too? Then a record for * does it, and that says nothing about this name.
     *
     * @param  list<string>  $wanted
     */
    public function isWild(string $host, array $wanted): bool
    {
        if ($host === Name::base($host)) {
            return false;
        }
        $found = $this->fromSource('bloxent-'.bin2hex(random_bytes(6)).strstr($host, '.'));

        return $found === null || array_intersect($found, $wanted) !== [];
    }

    /**
     * Only the name servers of the domain are asked. What a resolver in between says is no proof.
     *
     * @return 'right'|'missing'|'unknown'
     */
    public function text(string $host, string $text): string
    {
        $found = $this->askSource($host, 'TXT');

        return match (true) {
            $found === null => 'unknown',
            in_array($text, array_map(trim(...), $found), true) => 'right',
            default => 'missing',
        };
    }

    /**
     * One of the records is enough. A name server that did not answer about one of them has not said that there is none.
     *
     * @param  list<array{string, string}>  $records  name and text
     * @return 'right'|'missing'|'unknown'
     */
    public function proof(array $records): string
    {
        $said = [];
        foreach ($records as [$host, $text]) {
            if (($said[] = $this->text($host, $text)) === 'right') {
                return 'right';
            }
        }

        return in_array('unknown', $said, true) ? 'unknown' : 'missing';
    }

    /**
     * Do CAA records keep Let's Encrypt from giving a certificate? The nearest name that has any decides (RFC 8659). No answer counts as no
     * obstacle: the authority asks for itself.
     */
    public function isForbiddenByCaa(string $host): bool
    {
        for (; str_contains($host, '.'); $host = substr($host, strpos($host, '.') + 1)) {
            $found = $this->askSource($host, 'CAA');
            if ($found) {
                return self::keepsOut($found);
            }
        }

        return false;
    }

    /** @param list<string> $records each "tag value" */
    public static function keepsOut(array $records): bool
    {
        $issue = array_filter($records, fn (string $one): bool => str_starts_with($one, 'issue '));

        return $issue !== [] && ! array_any($issue, fn (string $one): bool => trim(explode(';', substr($one, 6))[0]) === 'letsencrypt.org');
    }

    /** @return list<string>|null what an ordinary resolver says; null: it says nothing */
    public function addresses(string $host): ?array
    {
        $four = $this->ask($this->resolver, $host, 'A');
        $six = $this->ask($this->resolver, $host, 'AAAA');

        return $four === null && $six === null ? null : array_map(self::tidy(...), [...$four ?? [], ...$six ?? []]);
    }

    /** @return list<string>|null */
    private function fromSource(string $host): ?array
    {
        $alias = $this->askSource($host, 'CNAME');
        if ($alias === null) {
            return null;
        }
        if ($alias !== []) {
            return $this->addresses($alias[0]);
        }
        $four = $this->askSource($host, 'A');
        $six = $this->askSource($host, 'AAAA');

        return $four === null || $six === null ? null : array_map(self::tidy(...), [...$four, ...$six]);
    }

    /** @return list<string>|null */
    private function askSource(string $host, string $type): ?array
    {
        foreach (array_slice($this->sources($host), 0, 3) as $server) {
            if (($found = $this->ask($server, $host, $type, false)) !== null) {
                return $found;
            }
        }

        return null;
    }

    /** @return list<string> addresses of the name servers in charge */
    private function sources(string $host): array
    {
        $parts = explode('.', $host);
        while (count($parts) >= 2) {
            $zone = implode('.', $parts);
            $found = Cache::remember('proxy:ns:'.sha1("$this->resolver $zone"), 300, function () use ($zone): array {
                $all = [];
                foreach (array_slice($this->ask($this->resolver, $zone, 'NS') ?? [], 0, 4) as $name) {
                    // Whoever has a domain says where its name servers are. They may not be inside our network.
                    $all = [...$all, ...array_filter($this->ask($this->resolver, $name, 'A') ?? [], fn (string $one): bool => self::isPublic($one) || $one === $this->resolver)];
                }

                return $all;
            });
            if ($found !== []) {
                return $found;
            }
            array_shift($parts);
        }

        return [];
    }

    /** @return list<string>|null the contents of the records, or null when the server said nothing useful */
    private function ask(string $server, string $host, string $type, bool $further = true): ?array
    {
        $place = (str_contains($server, ':') ? "[$server]" : $server).':53';
        $socket = @stream_socket_client("udp://$place", $code, $said, 2);
        if ($socket === false) {
            return null;
        }
        $question = '';
        $answer = '';
        for ($try = 0; $try < 2 && $answer === ''; $try++) {
            $question = self::question(random_int(0, 0xFFFF), $host, self::TYPES[$type], $further);
            @fwrite($socket, $question);
            // Something that does not belong to the question is passed over.
            for ($end = microtime(true) + 1.5; $answer === '' && ($left = $end - microtime(true)) > 0;) {
                stream_set_timeout($socket, (int) $left, (int) (fmod($left, 1) * 1_000_000));
                $got = (string) @fread($socket, 4096);
                if ($got === '' && ! stream_get_meta_data($socket)['timed_out']) {
                    // Nobody listens there.
                    break;
                }
                self::isFor($got, $question) && $answer = $got;
            }
        }
        fclose($socket);
        if ($answer !== '' && (ord($answer[2]) & 0x02) !== 0) {
            $answer = $this->askLong($place, $question);
        }

        return self::read($answer, $question);
    }

    /** The answer was too long for one packet and came cut off: the same question again, over TCP. */
    private function askLong(string $place, string $question): string
    {
        $socket = @stream_socket_client("tcp://$place", $code, $said, 2);
        if ($socket === false) {
            return '';
        }
        stream_set_timeout($socket, 3);
        @fwrite($socket, pack('n', strlen($question)).$question);
        $length = (string) @stream_get_contents($socket, 2);
        $answer = strlen($length) === 2 ? (string) @stream_get_contents($socket, unpack('n', $length)[1]) : '';
        fclose($socket);

        return $answer;
    }

    /** Has it the number and the question that we sent? */
    private static function isFor(string $answer, string $question): bool
    {
        return strlen($answer) >= strlen($question) && substr($answer, 0, 2) === substr($question, 0, 2) && (ord($answer[2]) & 0x80) !== 0 && substr($answer, 4, 2) === "\0\1"
            && strcasecmp(substr($answer, 12, strlen($question) - 12), substr($question, 12)) === 0;
    }

    public static function question(int $id, string $host, int $type, bool $further = true): string
    {
        $name = implode('', array_map(fn (string $part): string => chr(strlen($part)).$part, explode('.', $host)))."\0";

        return pack('n6', $id, $further ? 0x0100 : 0, 1, 0, 0, 0).$name.pack('n2', $type, 1);
    }

    /** @return list<string>|null */
    public static function read(string $answer, string $question): ?array
    {
        if (! self::isFor($answer, $question)) {
            return null;
        }
        $head = unpack('nid/nflags/nquestions/nanswers', $answer);
        $code = $head['flags'] & 0x0F;
        $type = unpack('n', $question, strlen($question) - 4)[1];
        // 0: here you are. 3: there is no such name. All else, or one that is still cut off, is no answer.
        if (($code !== 0 && $code !== 3) || ($head['flags'] & 0x0200) !== 0) {
            return null;
        }
        // Asked not to look further, a server that is not in charge only says who is.
        if ((ord($question[2]) & 0x01) === 0 && ($head['flags'] & 0x0400) === 0) {
            return null;
        }
        $at = strlen($question);
        $found = [];
        for ($i = 0; $i < $head['answers'] && $at + 10 < strlen($answer); $i++) {
            self::name($answer, $at);
            if ($at + 10 > strlen($answer)) {
                break;
            }
            $one = unpack('ntype/nclass/Nttl/nlength', $answer, $at);
            $at += 10;
            $data = substr($answer, $at, $one['length']);
            if ($one['type'] === $type && strlen($data) === $one['length']) {
                $inner = $at;
                $found[] = match ($type) {
                    1, 28 => (string) @inet_ntop($data),
                    16 => self::pieces($data),
                    // Flags, the length of the tag, the tag and its value.
                    257 => strtolower(substr($data, 2, ord($data[1] ?? "\0")).' '.substr($data, 2 + ord($data[1] ?? "\0"))),
                    default => strtolower(self::name($answer, $inner)),
                };
            }
            $at += $one['length'];
        }

        return array_values(array_filter($found, fn (string $one): bool => $one !== ''));
    }

    /** A long text comes in pieces, each with its length in front. */
    private static function pieces(string $data): string
    {
        $text = '';
        for ($at = 0; $at < strlen($data); $at += 1 + ord($data[$at])) {
            $text .= substr($data, $at + 1, ord($data[$at]));
        }

        return $text;
    }

    /** Reads a name and moves on behind it. Names may point back to earlier ones. */
    private static function name(string $answer, int &$at): string
    {
        $parts = [];
        $read = $at;
        $jumped = false;
        for ($steps = 0; $steps < 128; $steps++) {
            $length = ord($answer[$read] ?? "\0");
            if (($length & 0xC0) === 0xC0) {
                $jumped || $at = $read + 2;
                $jumped = true;
                $read = (($length & 0x3F) << 8) | ord($answer[$read + 1] ?? "\0");

                continue;
            }
            $read++;
            if ($length === 0) {
                break;
            }
            $parts[] = substr($answer, $read, $length);
            $read += $length;
        }
        $jumped || $at = $read;

        return implode('.', $parts);
    }

    /** One way to write an address, so that they can be compared. */
    public static function tidy(string $address): string
    {
        $raw = @inet_pton($address);

        return $raw === false ? $address : (string) inet_ntop($raw);
    }

    /** Once a day Cloudflare's own list. Without a whole answer the last good one stays, and before the first one ours. */
    public static function askCloudflare(): void
    {
        if (! Cache::add('proxy:cloudflare:asked', true, 86400)) {
            return;
        }
        rescue(function (): void {
            $said = (array) Http::timeout(8)->connectTimeout(4)->get('https://api.cloudflare.com/client/v4/ips')->throw()->json('result');
            $all = [...(array) ($said['ipv4_cidrs'] ?? []), ...(array) ($said['ipv6_cidrs'] ?? [])];
            if (count($all) >= 10 && count($all) < 500 && array_all($all, self::isRange(...))) {
                Cache::forever('proxy:cloudflare', $all);
            }
        }, null, false);
    }

    /** "104.16.0.0/13". Never one so wide that half the world would count as Cloudflare. */
    public static function isRange(mixed $range): bool
    {
        if (! is_string($range) || preg_match('#^([0-9a-f.:]+)/(\d{1,3})$#D', $range, $found) !== 1 || ($raw = @inet_pton($found[1])) === false) {
            return false;
        }

        return $found[2] >= (strlen($raw) === 4 ? 8 : 20) && $found[2] <= strlen($raw) * 8;
    }

    /** @param list<string>|null $ranges */
    public static function isCloudflare(string $address, ?array $ranges = null): bool
    {
        $raw = @inet_pton($address);
        foreach ($ranges ?? Cache::get('proxy:cloudflare') ?? self::CLOUDFLARE as $range) {
            [$start, $bits] = explode('/', $range);
            $start = (string) inet_pton($start);
            if ($raw === false || strlen($raw) !== strlen($start)) {
                continue;
            }
            $bytes = intdiv((int) $bits, 8);
            $rest = 0xFF << (8 - (int) $bits % 8) & 0xFF;
            if (substr($raw, 0, $bytes) === substr($start, 0, $bytes) && ($rest === 0 || (ord($raw[$bytes]) & $rest) === (ord($start[$bytes]) & $rest))) {
                return true;
            }
        }

        return false;
    }

    public static function isPublic(string $address): bool
    {
        // 100.64.0.0/10 belongs to providers and private meshes; PHP counts it as public.
        if (str_starts_with($address, '100.') && ($second = (int) explode('.', $address)[1]) >= 64 && $second < 128) {
            return false;
        }

        return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE | FILTER_FLAG_GLOBAL_RANGE) !== false;
    }
}
