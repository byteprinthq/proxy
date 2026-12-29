<?php

// What can be tested without a panel: names, answers of name servers, addresses. php units.php <folder> [address of the name server of the tests]
declare(strict_types=1);

// Stands for the error of Node, which needs a booted panel to find its words.
namespace Node {
    class Trouble extends \RuntimeException
    {
        public function __construct(public readonly string $reason) {}
    }
}

namespace Pterodactyl\Services\Extensions {
    class ExtensionSettings {}
}

namespace Illuminate\Support\Facades {
    class Cache
    {
        public static function get(string $key): mixed
        {
            return null;
        }

        public static function remember(string $key, int $seconds, callable $make): mixed
        {
            return $make();
        }
    }
}

namespace {
    use WebDomains\Dns;
    use WebDomains\Name;
    use WebDomains\Refused;
    use WebDomains\Rules;

    foreach (['Refused', 'Suffixes', 'Name', 'Rules', 'Dns', 'Names'] as $file) {
        require "$argv[1]/php/$file.php";
    }
    $wrong = $asked = 0;
    $is = function (string $what, mixed $want, mixed $got) use (&$wrong, &$asked): void {
        $asked++;
        if ($want !== $got) {
            $wrong++;
            echo "WRONG $what: wanted ", json_encode($want), ', got ', json_encode($got), "\n";
        }
    };
    $read = function (string $typed): string {
        try {
            return Name::read($typed);
        } catch (Refused $refused) {
            return "!$refused->reason";
        }
    };
    foreach ([
        'map.example.com' => 'map.example.com', ' HTTPS://Map.Example.com/ ' => 'map.example.com', 'example.com.' => 'example.com', 'münchen.example' => 'xn--mnchen-3ya.example', 'خريطة.example.com' => 'xn--mgbt9evb1a.example.com',
        '' => '!empty', '*.example.com' => '!wildcard', 'example.com/map' => '!only_name', 'example.com:8100' => '!only_name', 'example' => '!not_a_name', '10.0.0.1' => '!not_a_name', '-a.example.com' => '!not_a_name', 'a..com' => '!not_a_name',
        'a b.com' => '!not_a_name', '{env.X}.com' => '!not_a_name', 'a_b.com' => '!not_a_name', str_repeat('a', 64).'.com' => '!not_a_name', str_repeat('a.', 100).'com' => '!not_a_name', "a.com\nb.com" => '!not_a_name', '::1' => '!only_name',
        // A Cyrillic a, a Greek o, and whole words in one script.
        'pаypal.com' => '!mixed', 'xn--pypal-4ve.com' => '!mixed', 'gοogle.com' => '!mixed', 'пример.com' => 'xn--e1afmkfd.com', '例え.example.com' => 'xn--r8jz45g.example.com', 'co.uk' => '!ending', 'xn--p1ai' => '!not_a_name', 'xn--55qx5d.cn' => '!ending', 'github.io' => 'github.io',
    ] as $typed => $want) {
        $typed === 'خريطة.example.com' ? $is($typed, true, str_starts_with($read($typed), 'xn--')) : $is((string) $typed, $want, $read((string) $typed));
    }
    foreach (['a.example.com' => 'example.com', 'example.com' => 'example.com', 'x.y.example.co.uk' => 'example.co.uk', 'a.example.de' => 'example.de', 'a.b.io' => 'b.io', 'shop.ab.io' => 'ab.io', 'mapa.abc.de' => 'abc.de', 'x.me.github.io' => 'me.github.io', 'co.uk' => 'co.uk', 'a.b.c.ck' => 'b.c.ck', 'x.www.ck' => 'www.ck', 'a.b.test' => 'b.test',
        'a.b.xn--55qx5d.cn' => 'b.xn--55qx5d.cn'] as $name => $want) {
        $is("base $name", $want, Name::base($name));
    }
    $is('below', [true, true, false, false], [Name::isAtOrBelow('a.b.com', 'b.com'), Name::isAtOrBelow('b.com', 'b.com'), Name::isAtOrBelow('ab.com', 'b.com'), Name::isAtOrBelow('b.com', '')]);
    $is('above', [['b.shop.co.uk', 'shop.co.uk'], [], []], [Name::above('a.b.shop.co.uk'), Name::above('shop.co.uk'), Name::above('co.uk')]);
    $is('short', ['@', 'map', '_bloxent.map', '_bloxent'], array_map(Name::short(...), ['shop.co.uk', 'map.shop.co.uk', '_bloxent.map.shop.co.uk', '_bloxent.shop.co.uk']));
    $is('shown', ['münchen.de', 'xn--pypal-4ve.com'], [Name::shown('xn--mnchen-3ya.de'), Name::shown('xn--pypal-4ve.com')]);
    $is('inside', [true, false], [Name::isInside('map.lan'), Name::isInside('map.land')]);

    $here = ['203.0.113.10', '2001:db8::1'];
    foreach (['missing' => [], 'right' => ['203.0.113.10'], 'wrong' => ['198.51.100.7'], 'extra' => ['203.0.113.10', '2001:db8::2'], 'cdn' => ['104.21.3.4', '2606:4700::1']] as $want => $found) {
        $is("judge $want", $want, Dns::judge($found, $here));
    }
    foreach (['104.16.0.0' => true, '104.23.255.255' => true, '104.28.0.0' => false, '173.245.48.1' => true, '173.245.64.0' => false, '2606:4700:3030::1' => true, '2606:4701::1' => false, '2a06:98c7::1' => true, 'x' => false] as $address => $want) {
        $is("cloudflare $address", $want, Dns::isCloudflare($address));
    }
    foreach (['10.0.0.1' => false, '100.64.1.1' => false, '127.0.0.1' => false, '169.254.169.254' => false, '8.8.8.8' => true, '::1' => false, 'fd00::1' => false, '2606:4700::1' => true] as $address => $want) {
        $is("public $address", $want, Dns::isPublic($address));
    }

    $head = fn (int $id, int $flags, int $answers): string => pack('n6', $id, $flags, 1, $answers, 0, 0);
    $ask = fn (int $type, bool $further = true): string => Dns::question(7, 'map.shop.test', $type, $further);
    $asks = fn (int $type): string => substr($ask($type), 12);
    $record = fn (int $type, string $data): string => "\xc0\x0c".pack('nnNn', $type, 1, 60, strlen($data)).$data;
    $is('one address', ['203.0.113.10'], Dns::read($head(7, 0x8180, 1).$asks(1).$record(1, inet_pton('203.0.113.10')), $ask(1)));
    $is('alias before it', ['203.0.113.10'], Dns::read($head(7, 0x8180, 2).$asks(1).$record(5, "\x01x\xc0\x10").$record(1, inet_pton('203.0.113.10')), $ask(1)));
    $is('the alias', ['x.shop.test'], Dns::read($head(7, 0x8180, 1).$asks(5).$record(5, "\x01x\xc0\x10"), $ask(5)));
    $is('text in pieces', ['byteprint=abc'], Dns::read($head(7, 0x8180, 1).$asks(16).$record(16, "\x05bytep\x08rint=abc"), $ask(16)));
    $is('who may give certificates', ['issue ca.example'], Dns::read($head(7, 0x8180, 1).$asks(257).$record(257, "\x00\x05issueca.example"), $ask(257)));
    $is('another authority only', true, Dns::keepsOut(['issue ca.example', 'iodef mailto:a@example.com']));
    $is("Let's Encrypt named", false, Dns::keepsOut(['issue ca.example', 'issue letsencrypt.org; validationmethods=http-01']));
    $is('nobody at all', true, Dns::keepsOut(['issue ;']));
    $is('only where to report', false, Dns::keepsOut(['iodef mailto:a@example.com']));
    // A list of the whole node that was cut never proves that a name is gone.
    $lists = 0;
    $own = function () use (&$lists): array {
        $lists++;

        return [['name' => 'a.test', 'port' => 1], ['name' => 'b.test', 'port' => 2]];
    };
    $is('cut list: the server is asked', ['a.test', 'b.test'], array_keys(WebDomains\Names::there([['name' => 'a.test', 'port' => 1]], ['a.test', 'b.test'], $own)));
    $is('all in the list: nobody else is asked', [['a.test'], 1], [array_keys(WebDomains\Names::there([['name' => 'a.test', 'port' => 1]], ['a.test'], $own)), $lists]);
    $is('no list of the node', ['a.test', 'b.test'], array_keys(WebDomains\Names::there(null, ['a.test'], $own)));
    $is('too long for one answer', false, WebDomains\Names::whole(fn (): array => throw new Node\Trouble('too_many')));
    $is('no such name', [], Dns::read($head(7, 0x8183, 0).$asks(1), $ask(1)));
    $is('server failure', null, Dns::read($head(7, 0x8182, 0).$asks(1), $ask(1)));
    $is('answer to another question', null, Dns::read($head(8, 0x8180, 0).$asks(1), $ask(1)));
    $is('nothing', null, Dns::read('', $ask(1)));
    $is('cut off', [], Dns::read($head(7, 0x8180, 3).$asks(1).substr($record(1, inet_pton('203.0.113.10')), 0, 14), $ask(1)));
    $is('name that points to itself', 0, count(Dns::read($head(7, 0x8180, 1).$asks(1).$record(5, "\xc0\x29"), $ask(1)) ?? []));
    $is('about another name', null, Dns::read($head(7, 0x8180, 1).substr(Dns::question(7, 'map.evil.test', 1), 12).$record(1, inet_pton('203.0.113.10')), $ask(1)));
    $is('about another type', null, Dns::read($head(7, 0x8180, 1).$asks(16).$record(1, inet_pton('203.0.113.10')), $ask(1)));
    $is('a question is no answer', null, Dns::read($head(7, 0x0100, 0).$asks(1), $ask(1)));
    $is('letters in another size', ['203.0.113.10'], Dns::read($head(7, 0x8180, 1).str_replace('shop', 'sHoP', $asks(1)).$record(1, inet_pton('203.0.113.10')), $ask(1)));
    $is('too long for one packet', null, Dns::read($head(7, 0x8380, 0).$asks(16), $ask(16)));
    $is('not in charge', [null, []], [Dns::read($head(7, 0x8000, 0).$asks(16), $ask(16, false)), Dns::read($head(7, 0x8400, 0).$asks(16), $ask(16, false))]);
    $is('question without recursion', "\0\0", substr(Dns::question(7, 'a.test', 1, false), 2, 2));
    if (($argv[2] ?? '') !== '') {
        // With the name server of dns.py.
        $rules = (new ReflectionClass(Rules::class))->newInstanceWithoutConstructor();
        (new ReflectionMethod(Rules::class, '__construct'))->invoke($rules, ['resolver' => $argv[2]] + Rules::START);
        $many = array_map(fn (int $i): string => "something=$i".str_repeat('x', 40), range(1, 30));
        file_get_contents("http://$argv[2]:8053/", false, stream_context_create(['http' => ['method' => 'POST', 'header' => 'Content-Type: application/json', 'content' => json_encode([
            'long.shop.test' => ['TXT' => [...$many, 'bloxent=abc']], 'told.shop.test' => ['TXT' => [], 'old' => ['TXT' => ['bloxent=abc']]], 'other.shop.test' => ['TXT' => ['bloxent=abc'], 'foreign' => true],
            '_byteprint.kept.test' => ['TXT' => ['byteprint=abc']], '_bloxent.new.test' => ['TXT' => ['bloxent=abc']], '_byteprint.mixed.test' => ['TXT' => ['bloxent=abc']], '_bloxent.half.test' => ['TXT' => ['bloxent=abc'], 'foreign' => true], '_byteprint.half.test' => ['TXT' => []],
            'map.shop.test' => ['A' => [$here[0]]], '*.wild.test' => ['A' => [$here[0]]],
        ])]]));
        $dns = new Dns($rules);
        $is('long answer over TCP', 'right', $dns->text('long.shop.test', 'bloxent=abc'));
        $is('what only a resolver says', 'missing', $dns->text('told.shop.test', 'bloxent=abc'));
        $is('an answer to another question', 'unknown', $dns->text('other.shop.test', 'bloxent=abc'));
        $is('no name server in charge', 'unknown', $dns->text('nobody.example', 'bloxent=abc'));
        $proof = fn (string $name): string => $dns->proof([["_bloxent.$name", 'bloxent=abc'], ["_byteprint.$name", 'byteprint=abc']]);
        $is('the record of today, the one from before, a mixture, none, one without an answer', ['right', 'right', 'missing', 'missing', 'unknown'], array_map($proof, ['new.test', 'kept.test', 'mixed.test', 'none.test', 'half.test']));
        $is('leads here for sure', ['right', true], (fn (array $look): array => [$look['verdict'], $look['sure']])($dns->look('map.shop.test', $here)));
        $is('wild', [true, false], [$dns->isWild('a.wild.test', $here), $dns->isWild('map.shop.test', $here)]);
    }
    echo $wrong === 0 ? "all $asked right\n" : "$wrong of $asked wrong\n";
    exit($wrong === 0 ? 0 : 1);
}
