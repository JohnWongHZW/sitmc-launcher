<?php

declare(strict_types=1);

/**
 * Framework-free unit tests for sitmc-launcher's pure rules and builders.
 *
 * Run with: `php tests/run.php`
 */

namespace Illuminate\Http {
    if (! class_exists(Response::class)) {
        class Response
        {
            public function __construct(
                public string $content = '',
                public int $status = 200,
                public array $headers = [],
            ) {}
        }
    }
}

namespace {
    spl_autoload_register(static function (string $class): void {
        $prefix = 'SITMinecraft\\Launcher\\';
        if (! str_starts_with($class, $prefix)) {
            return;
        }
        $relative = str_replace('\\', '/', substr($class, strlen($prefix)));
        $file = __DIR__.'/../src/'.$relative.'.php';
        if (is_file($file)) {
            require $file;
        }
    });

    use SITMinecraft\Launcher\Announcement\AnnouncementBuilder;
    use SITMinecraft\Launcher\Http\PackStreamResponse;
    use SITMinecraft\Launcher\Interop\InteropRules;
    use SITMinecraft\Launcher\Interop\PeerMerger;
    use SITMinecraft\Launcher\Interop\SiteDocumentBuilder;
    use SITMinecraft\Launcher\Manifest\ExternalPackProbe;
    use SITMinecraft\Launcher\Manifest\ManifestBuilder;
    use SITMinecraft\Launcher\Skin\TextureRules;
    use SITMinecraft\Launcher\Update\SemanticVersion;
    use SITMinecraft\Launcher\Update\UpdateBuilder;

    $passed = 0;
    $failed = 0;

    $check = static function (string $name, bool $condition, string $detail = '') use (&$passed, &$failed): void {
        if ($condition) {
            $passed++;
            echo "PASS  {$name}\n";
        } else {
            $failed++;
            echo "FAIL  {$name}".($detail !== '' ? " ({$detail})" : '')."\n";
        }
    };

    // 1. TextureRules: Steve 64x64 + 64x32, Alex 64x64 only, Cape 2:1 HD up to max_texture_width
    $check('steve accepts modern 64x64', TextureRules::dimensionProblem('steve', 64, 64) === null);
    $check('steve accepts legacy 64x32', TextureRules::dimensionProblem('steve', 64, 32) === null);
    $check('steve accepts HD 128x128', TextureRules::dimensionProblem('steve', 128, 128) === null);
    $check('steve accepts HD 128x64', TextureRules::dimensionProblem('steve', 128, 64) === null);
    $check('steve rejects 64x96', TextureRules::dimensionProblem('steve', 64, 96) !== null);

    $check('alex accepts modern 64x64', TextureRules::dimensionProblem('alex', 64, 64) === null);
    $check('alex accepts HD 128x128', TextureRules::dimensionProblem('alex', 128, 128) === null);
    $check('alex rejects legacy 64x32', TextureRules::dimensionProblem('alex', 64, 32) !== null);

    $check('cape accepts 64x32', TextureRules::dimensionProblem('cape', 64, 32) === null);
    $check('cape accepts 512x256', TextureRules::dimensionProblem('cape', 512, 256) === null);
    $check('cape accepts 1280x640 under default 8192', TextureRules::dimensionProblem('cape', 1280, 640) === null);
    $check('cape accepts 2048x1024 under default 8192', TextureRules::dimensionProblem('cape', 2048, 1024) === null);
    $check('cape rejects 1280x640 when admin sets max_texture_width=1024', TextureRules::dimensionProblem('cape', 1280, 640, 1024) !== null);
    $check('cape rejects square 64x64', TextureRules::dimensionProblem('cape', 64, 64) !== null);
    $check('non-multiple 100x50 rejected', TextureRules::dimensionProblem('cape', 100, 50) !== null);
    $check('zero width rejected', TextureRules::dimensionProblem('steve', 0, 64) !== null);

    $check('resolveMaxWidth uses configured numeric string', TextureRules::resolveMaxWidth('2048') === 2048);
    $check('resolveMaxWidth falls back to 8192 when empty', TextureRules::resolveMaxWidth('') === 8192);
    $check('resolveMaxWidth falls back to 8192 when below 64', TextureRules::resolveMaxWidth(32) === 8192);

    $check('nameAllowed accepts empty regexp', TextureRules::nameAllowed('测试皮肤', '') === true);
    $check('nameAllowed supports delimited Blessing Skin regexp', TextureRules::nameAllowed('Sample_01', '/^[A-Za-z0-9_]+$/') === true);
    $check('nameAllowed rejects mismatch on delimited regexp', TextureRules::nameAllowed('bad name!', '/^[A-Za-z0-9_]+$/') === false);
    $check('nameAllowed supports bare undelimited pattern', TextureRules::nameAllowed('Sample_01', '^[A-Za-z0-9_]+$') === true);
    $check('nameAllowed fails open on broken admin regexp', TextureRules::nameAllowed('anything', '/[unclosed') === true);

    $check('sameSlotCategory matches steve and alex', TextureRules::sameSlotCategory('steve', 'alex') === true);
    $check('sameSlotCategory separates cape from skin', TextureRules::sameSlotCategory('cape', 'steve') === false);
    $check('sameSlotCategory matches cape and cape', TextureRules::sameSlotCategory('cape', 'cape') === true);

    // 2. ManifestBuilder ETag stability (excludes volatile generated_at)
    $manifestBuilder = new ManifestBuilder('https://skin.sitmc.club');
    $rows = [[
        'id' => 'survival',
        'name' => '生存世界',
        'description' => '主服',
        'sort' => 1,
        'revision' => 12,
        'game_version' => '26.2',
        'loader' => 'fabric',
        'loader_version' => '0.19.5',
        'pack_sha1' => str_repeat('a', 40),
        'pack_size' => 1024,
        'server_address' => 'play.sitmc.club',
        'server_port' => 25565,
        'required' => true,
        'enabled' => true,
    ]];
    $docA = $manifestBuilder->buildWithFeatured($rows, ['survival'], '2.0.0', '2.2.0', false, 1700000000);
    $docB = $manifestBuilder->buildWithFeatured($rows, ['survival'], '2.0.0', '2.2.0', false, 1700000099);
    $etagA = $manifestBuilder->etag($docA);
    $etagB = $manifestBuilder->etag($docB);
    $check('manifest ETag stays identical across timestamps when content unchanged', $etagA === $etagB, "{$etagA} vs {$etagB}");
    $check('manifest featured instance gets sort=-1', $docA['instances'][0]['sort'] === -1);

    $rowsChanged = $rows;
    $rowsChanged[0]['revision'] = 13;
    $docC = $manifestBuilder->buildWithFeatured($rowsChanged, ['survival'], '2.0.0', '2.2.0', false, 1700000099);
    $check('manifest ETag changes when revision changes', $manifestBuilder->etag($docC) !== $etagA);
    $check('ifNoneMatch accepts weak ETag from proxy', InteropRules::ifNoneMatch('W/'.$etagA, $etagA) === true);
    $check('ifNoneMatch accepts comma list', InteropRules::ifNoneMatch('"other", W/'.$etagA, $etagA) === true);

    // 3. PackStreamResponse HTTP Range parsing
    $rFull = PackStreamResponse::parseRange(null, 1000);
    $check('range absent returns 200', $rFull['status'] === 200 && $rFull['start'] === 0 && $rFull['end'] === 999);
    $rPartial = PackStreamResponse::parseRange('bytes=100-199', 1000);
    $check('range bytes=100-199 returns 206', $rPartial === ['status' => 206, 'start' => 100, 'end' => 199]);
    $rOpen = PackStreamResponse::parseRange('bytes=500-', 1000);
    $check('range bytes=500- returns 206 to EOF', $rOpen === ['status' => 206, 'start' => 500, 'end' => 999]);
    $rSuffix = PackStreamResponse::parseRange('bytes=-200', 1000);
    $check('range bytes=-200 returns last 200 bytes', $rSuffix === ['status' => 206, 'start' => 800, 'end' => 999]);
    $rClamp = PackStreamResponse::parseRange('bytes=900-5000', 1000);
    $check('range clamps end to file size - 1', $rClamp === ['status' => 206, 'start' => 900, 'end' => 999]);
    $rInvalid = PackStreamResponse::parseRange('bytes=1000-1200', 1000);
    $check('range past EOF returns 416', $rInvalid['status'] === 416);
    $rReversed = PackStreamResponse::parseRange('bytes=500-100', 1000);
    $check('reversed range returns 416', $rReversed['status'] === 416);
    $rMulti = PackStreamResponse::parseRange('bytes=0-10, 20-30', 1000);
    $check('multi-range falls back to 200', $rMulti['status'] === 200);

    // 4. SSRF guard (initial + redirects), announcements, updates, interop builders
    $check('publicHost rejects localhost and private IPv4', ! InteropRules::publicHost('127.0.0.1') && ! InteropRules::publicHost('192.168.1.1') && ! InteropRules::publicHost('localhost'));
    $check('publicHost accepts public domain', InteropRules::publicHost('cloud.sitmc.club') === true);
    $check('probe allows public HTTPS redirect', ExternalPackProbe::resolveRedirectUrl('https://cdn.example.com/a/pack.mrpack', 'https://dl.example.com/b/pack.mrpack') === 'https://dl.example.com/b/pack.mrpack');
    $check('probe resolves relative redirect on same public host', ExternalPackProbe::resolveRedirectUrl('https://cdn.example.com/a/pack.mrpack', '/v2/pack.mrpack') === 'https://cdn.example.com/v2/pack.mrpack');
    $check('probe blocks redirect to loopback IP', ExternalPackProbe::resolveRedirectUrl('https://cdn.example.com/pack.mrpack', 'http://127.0.0.1/secret') === null);
    $check('probe blocks redirect to private RFC1918 IP', ExternalPackProbe::resolveRedirectUrl('https://cdn.example.com/pack.mrpack', 'http://169.254.169.254/latest/meta-data') === null);
    $check('probe blocks non-HTTP scheme redirect', ExternalPackProbe::resolveRedirectUrl('https://cdn.example.com/pack.mrpack', 'file:///etc/passwd') === null);

    $annBuilder = new AnnouncementBuilder();
    $anns = $annBuilder->build([[
        'announcement_id' => 'hello',
        'title' => 'Hello',
        'content' => 'Body',
        'type' => 'notification',
        'priority' => 'normal',
        'starts_at' => '2026-01-01T00:00:00Z',
        'ends_at' => '2027-01-01T00:00:00Z',
        'published_at' => '2026-01-01T00:00:00Z',
        'enabled' => true,
    ]], strtotime('2026-06-01T00:00:00Z'));
    $check('AnnouncementBuilder outputs active announcement', count($anns) === 1 && $anns[0]['id'] === 'hello');

    $check('SemanticVersion orders 1.10.0 > 1.9.0', SemanticVersion::isNewer('1.10.0', '1.9.0') === true);
    $check('SemanticVersion orders release > beta', SemanticVersion::isNewer('1.3.0', '1.3.0-beta.1') === true);

    $updateBuilder = new UpdateBuilder();
    $latest = $updateBuilder->latest([[
        'id' => 1,
        'channel' => 'release',
        'version' => '2.2.4',
        'notes' => 'Notes',
        'pub_date' => '2026-11-30T00:00:00Z',
        'enabled' => true,
    ]], 'release');
    $check('UpdateBuilder selects release metadata', $latest !== null && $latest['version'] === '2.2.4');

    $siteBuilder = new SiteDocumentBuilder('skin.sitmc.club', new PeerMerger());
    $siteDoc = $siteBuilder->build([], ['site' => ['id' => 'sitmc', 'name' => 'SITMC', 'description' => '', 'domain' => 'skin.sitmc.club'], 'now' => 1700000000]);
    $check('SiteDocumentBuilder builds valid empty site doc', $siteDoc['site']['id'] === 'sitmc' && $siteDoc['packs'] === [] && $siteDoc['peers'] === []);

    echo "\nSummary: {$passed} passed, {$failed} failed.\n";
    exit($failed === 0 ? 0 : 1);
}
