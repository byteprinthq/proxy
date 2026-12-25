<?php

// The sentence about ports another program holds, in every language. Inside a test panel with the extension installed: php held.php
declare(strict_types=1);

require '/app/vendor/autoload.php';
(require '/app/bootstrap/app.php')->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$wrong = $asked = 0;
$is = function (string $what, bool $right, mixed $got) use (&$wrong, &$asked): void {
    $asked++;
    $wrong += $right ? 0 : 1;
    if (! $right) {
        echo "WRONG $what: ", json_encode($got, JSON_UNESCAPED_UNICODE), "\n";
    }
};
$two = ['taken' => [['port' => 80], ['port' => 443]]];
$one = ['taken' => [['port' => 443]]];
$said = [];
foreach (['en', 'ar', 'de', 'fr', 'es', 'ru', 'zh-Hans', 'zh'] as $language) {
    app()->setLocale($language);
    $both = (string) WebDomains\Nodes::held($two);
    $single = (string) WebDomains\Nodes::held($one);
    $said[$language] = $both;
    $is("$language names the ports", str_contains($both, '80, 443') && str_contains($single, '443') && ! str_contains($both.$single, 'ext-') && ! str_contains($both, ':ports'), $both);
    $is("$language gives the command that shows the program", str_contains($both, "sudo ss -ltnp 'sport = :80 or sport = :443'") && str_contains($single, "sudo ss -ltnp 'sport = :443'"), [$both, $single]);
}
$is('each language has its own words', count(array_unique(array_slice($said, 0, 7))) === 7, $said);
$is('nothing held, nothing said', WebDomains\Nodes::held(['taken' => []]) === null && WebDomains\Nodes::held([]) === null, null);
echo "$asked asked, $wrong wrong\n";
exit($wrong === 0 ? 0 : 1);
