<?php

declare(strict_types=1);

use LaravelAwsOps\Security\StepUp;
use LaravelAwsOps\Signing\HttpMessageSignature;
use LaravelAwsOps\Signing\KeyPair;
use LaravelAwsOps\Signing\SignatureParameters;

$rfcFingerprint = 'b16c2d1bead1262639764fdb0ee4d3774599336bd493404cda4b1136c59f2062';
$helloDigest = 'sha-256=:X48E9qOokqqrvdts8nOJRJN3OWDUoyWxBf7kbu9DBPE=:';

/** The RFC 9421 B.1.4 test-key-ed25519, from its base64url seed. */
$rfcKey = static fn (): KeyPair => KeyPair::fromSeed((string) base64_decode(strtr('n4Ni-HpISpVObnQMW0wOhCKROaIKqKtW_2ZYb2p9KcU', '-_', '+/'), true));

/** @return array{0: SignatureParameters, 1: array<string, string>} */
$rfcB26 = static function (): array {
    $p = new SignatureParameters(
        components: ['"date"', '"@method"', '"@path"', '"@authority"', '"content-type"', '"content-length"'],
        created: 1618884473,
        keyId: 'test-key-ed25519',
    );

    return [$p, [
        '"date"' => 'Tue, 20 Apr 2021 02:07:55 GMT',
        '"@method"' => 'POST',
        '"@path"' => '/foo',
        '"@authority"' => 'example.com',
        '"content-type"' => 'application/json',
        '"content-length"' => '18',
    ]];
};

/** @return array{0: array<string, string>, 1: string} headers and expected base */
$packageRequest = static function (string $url, string $authority) use ($rfcKey, $rfcFingerprint, $helloDigest): array {
    $headers = HttpMessageSignature::signRequest(
        $rfcKey(), 'post', $url, '{"hello": "world"}',
        operator: 'Åsa Öberg', created: 1618884473, nonce: 'abcdefghijklmnop',
    );

    $base = implode("\n", [
        '"@method": POST',
        '"@authority": '.$authority,
        '"@path": /ops-agent/v1/cache/forget',
        '"@query": ?',
        '"content-digest": '.$helloDigest,
        '"ops-operator": %C3%85sa%20%C3%96berg',
        '"@signature-params": ("@method" "@authority" "@path" "@query" "content-digest" "ops-operator");created=1618884473;nonce="abcdefghijklmnop";keyid="'.$rfcFingerprint.'";alg="ed25519";tag="laravel-awsops-request"',
    ]);

    return [$headers, $base];
};

it('reproduces RFC 9421 B.2.6 (Ed25519)', function () use ($rfcKey, $rfcB26): void {
    $key = $rfcKey();
    [$p, $values] = $rfcB26();

    $expectedBase = implode("\n", [
        '"date": Tue, 20 Apr 2021 02:07:55 GMT',
        '"@method": POST',
        '"@path": /foo',
        '"@authority": example.com',
        '"content-type": application/json',
        '"content-length": 18',
        '"@signature-params": ("date" "@method" "@path" "@authority" "content-type" "content-length");created=1618884473;keyid="test-key-ed25519"',
    ]);

    $base = HttpMessageSignature::base($p, $values);
    $signature = $key->sign($base);

    expect($key->publicKeyBase64())->toBe('JrQLj5P/89iXES9+vFgrIy29clF9CC/oPPsw3c5D0bs=')
        ->and($base)->toBe($expectedBase)
        ->and(base64_encode($signature))->toBe('wqcAqbmYJ2ji2glfAMaRy4gruYYnx2nEFN2HN6jrnDnQCK1u02Gb04v9EDgwUPiu4A0w6vuQv5lIp5WPpBKRCw==')
        ->and(HttpMessageSignature::inputHeader($p, 'sig-b26'))
        ->toBe('sig-b26=("date" "@method" "@path" "@authority" "content-type" "content-length");created=1618884473;keyid="test-key-ed25519"')
        ->and(HttpMessageSignature::verify($key->publicKey, $p, $values, $signature))->toBeTrue();
});

it('fingerprints the RFC key', function () use ($rfcKey, $rfcFingerprint): void {
    expect($rfcKey()->keyId())->toBe($rfcFingerprint)
        ->and(KeyPair::fingerprint($rfcKey()->publicKey))->toBe($rfcFingerprint);
});

it('refuses a flipped byte', function () use ($rfcKey, $rfcB26): void {
    $key = $rfcKey();
    [$p, $values] = $rfcB26();
    $signature = $key->sign(HttpMessageSignature::base($p, $values));

    $flipped = $signature;
    $flipped[10] = chr(ord($flipped[10]) ^ 0x01);

    $changedValues = $values;
    $changedValues['"@path"'] = '/fop';

    expect(HttpMessageSignature::verify($key->publicKey, $p, $values, $flipped))->toBeFalse()
        ->and(HttpMessageSignature::verify($key->publicKey, $p, $changedValues, $signature))->toBeFalse()
        ->and(HttpMessageSignature::verify(KeyPair::generate()->publicKey, $p, $values, $signature))->toBeFalse()
        ->and(HttpMessageSignature::verify($key->publicKey, $p, $values, $signature))->toBeTrue();
});

it('returns false on wrong lengths', function () use ($rfcKey): void {
    $key = $rfcKey();
    $signature = $key->sign('message');

    expect(KeyPair::verify(substr($key->publicKey, 0, 31), 'message', $signature))->toBeFalse()
        ->and(KeyPair::verify($key->publicKey, 'message', substr($signature, 0, 63)))->toBeFalse()
        ->and(KeyPair::verify($key->publicKey, 'message', $signature))->toBeTrue();
});

it('computes RFC 9530 digests', function () use ($helloDigest): void {
    expect(HttpMessageSignature::contentDigest('{"hello": "world"}'))->toBe($helloDigest)
        ->and(HttpMessageSignature::contentDigest(''))->toBe('sha-256=:47DEQpj8HBSa+/TImW+5JCeuQeRkm5NMpJWZG3hSuFU=:');
});

it('matches digests strictly', function () use ($helloDigest): void {
    $body = '{"hello": "world"}';

    expect(HttpMessageSignature::digestMatches('sha-512=:AAAA:, '.$helloDigest, $body))->toBeTrue()
        ->and(HttpMessageSignature::digestMatches($helloDigest, $body))->toBeTrue()
        ->and(HttpMessageSignature::digestMatches(HttpMessageSignature::contentDigest(''), $body))->toBeFalse()
        ->and(HttpMessageSignature::digestMatches('sha-512=:AAAA:', $body))->toBeFalse()
        ->and(HttpMessageSignature::digestMatches('sha-256=X48E9qOokqqrvdts8nOJRJN3OWDUoyWxBf7kbu9DBPE=', $body))->toBeFalse()
        ->and(HttpMessageSignature::digestMatches(null, $body))->toBeFalse()
        ->and(HttpMessageSignature::digestMatches('sha-256=:X48E9qOokqqr!dts8nOJRJN3OWDUoyWxBf7kbu9DBPE=:', $body))->toBeFalse();
});

it('builds the package\'s request base', function (string $url, string $authority, string $otherAuthority) use ($rfcKey, $packageRequest, $helloDigest): void {
    [$headers, $expectedBase] = $packageRequest($url, $authority);
    $key = $rfcKey();

    $p = SignatureParameters::parse($headers['Signature-Input'], 'ops');
    expect($p)->not->toBeNull();

    $values = HttpMessageSignature::requestValues('POST', $authority, '/ops-agent/v1/cache/forget', '', $helloDigest, $headers['Ops-Operator']);
    $otherValues = HttpMessageSignature::requestValues('POST', $otherAuthority, '/ops-agent/v1/cache/forget', '', $helloDigest, $headers['Ops-Operator']);
    $signature = HttpMessageSignature::signatureBytes((string) HttpMessageSignature::signatureMember($headers['Signature']));

    expect($headers['Content-Digest'])->toBe($helloDigest)
        ->and($headers['Ops-Operator'])->toBe('%C3%85sa%20%C3%96berg')
        ->and(HttpMessageSignature::base($p, $values))->toBe($expectedBase)
        ->and($signature)->not->toBeNull()
        ->and(HttpMessageSignature::verify($key->publicKey, $p, $values, (string) $signature))->toBeTrue()
        ->and(HttpMessageSignature::verify($key->publicKey, $p, $otherValues, (string) $signature))->toBeFalse();
})->with([
    'non-default port kept' => ['http://Agent.Example.com:443/ops-agent/v1/cache/forget', 'agent.example.com:443', 'agent.example.com'],
    'default port dropped' => ['https://agent.example.com:443/ops-agent/v1/cache/forget', 'agent.example.com', 'agent.example.com:443'],
]);

it('round-trips parameters', function () use ($rfcFingerprint): void {
    $p = new SignatureParameters(
        components: [...HttpMessageSignature::RequestComponents, HttpMessageSignature::OperatorComponent],
        created: 1618884473,
        keyId: $rfcFingerprint,
        nonce: 'abcdefghijklmnop',
        alg: 'ed25519',
        tag: HttpMessageSignature::RequestTag,
    );

    $parsed = SignatureParameters::parse(HttpMessageSignature::inputHeader($p), 'ops');

    expect($parsed)->not->toBeNull()
        ->and($parsed->components)->toBe($p->components)
        ->and($parsed->created)->toBe($p->created)
        ->and($parsed->nonce)->toBe($p->nonce)
        ->and($parsed->keyId)->toBe($p->keyId)
        ->and($parsed->alg)->toBe($p->alg)
        ->and($parsed->tag)->toBe($p->tag)
        ->and($parsed->raw)->toBe($p->serialize());
});

it('parses the response binding component', function () use ($rfcFingerprint): void {
    $p = new SignatureParameters(
        components: HttpMessageSignature::ResponseComponents,
        created: 1618884473,
        keyId: $rfcFingerprint,
        alg: 'ed25519',
        tag: HttpMessageSignature::ResponseTag,
    );

    $parsed = SignatureParameters::parse(HttpMessageSignature::inputHeader($p), 'ops');

    expect($parsed)->not->toBeNull()
        ->and($parsed->components)->toBe(['"@status"', '"content-digest"', '"signature";req;key="ops"'])
        ->and($parsed->serialize())->toBe($p->serialize());
});

it('finds its label among others', function (): void {
    $parsed = SignatureParameters::parse('other=("@method");created=1, ops=("@path");created=2;keyid="k"', 'ops');

    expect($parsed)->not->toBeNull()
        ->and($parsed->components)->toBe(['"@path"'])
        ->and($parsed->created)->toBe(2)
        ->and($parsed->keyId)->toBe('k');
});

it('refuses malformed Signature-Input', function (string $header): void {
    expect(SignatureParameters::parse($header, 'ops'))->toBeNull();
})->with([
    'no ops label' => ['sig=("@method");created=1;keyid="k"'],
    'ops twice' => ['ops=("@method");created=1;keyid="k", ops=("@path");created=1;keyid="k"'],
    'quoted created' => ['ops=("@method");created="1";keyid="k"'],
    'missing created' => ['ops=("@method");keyid="k"'],
    'missing keyid' => ['ops=("@method");created=1'],
    'unknown parameter' => ['ops=("@method");created=1;keyid="k";expires=1'],
    'duplicate parameter' => ['ops=("@method");created=1;created=2;keyid="k"'],
    'unquoted component' => ['ops=(@method);created=1;keyid="k"'],
    'upper-case component' => ['ops=("@Method");created=1;keyid="k"'],
    'duplicate component' => ['ops=("@method" "@method");created=1;keyid="k"'],
    'empty list' => ['ops=();created=1;keyid="k"'],
    'nested list' => ['ops=(("@method"));created=1;keyid="k"'],
    'two spaces' => ['ops=("@method"  "@path");created=1;keyid="k"'],
    'trailing junk' => ['ops=("@method");created=1;keyid="k" junk'],
    'too long' => ['ops=("@method");created=1;keyid="'.str_repeat('k', 2048).'"'],
]);

it('never exposes the secret', function (): void {
    $key = KeyPair::generate();
    $secretB64 = $key->exportSecretKey();
    $secret = (string) base64_decode($secretB64, true);

    ob_start();
    print_r($key);
    var_dump($key);
    $dump = (string) ob_get_clean();

    expect($dump)->not->toContain($secret)
        ->not->toContain(substr($secret, 0, 32))
        ->not->toContain($secretB64)
        ->not->toContain(bin2hex($secret))
        ->not->toContain(bin2hex(substr($secret, 0, 32)))
        ->toContain($key->keyId());

    expect(fn () => serialize($key))->toThrow(LogicException::class);

    try {
        KeyPair::fromSecretKey('x');
        $this->fail('fromSecretKey accepted one byte');
    } catch (InvalidArgumentException $e) {
        expect($e->getMessage())->toBe('Not an Ed25519 secret key.')
            ->not->toContain('x');
    }
});

it('signs a step-up claim as a covered component', function () use ($rfcKey): void {
    $key = $rfcKey();
    $url = 'https://app.example.com/ops-agent/v1/health';

    $headers = HttpMessageSignature::signRequest($key, 'GET', $url, '', operator: 'Ann', created: 1700000100, nonce: 'abcdefghijklmnop', stepUp: 'totp:1700000000');

    expect($headers['Ops-Step-Up'])->toBe('totp:1700000000')
        ->and($headers['Signature-Input'])->toContain('"content-digest" "ops-operator" "ops-step-up");');

    $p = SignatureParameters::parse($headers['Signature-Input'], HttpMessageSignature::Label);
    $bytes = HttpMessageSignature::signatureBytes((string) HttpMessageSignature::signatureMember($headers['Signature']));
    $values = HttpMessageSignature::requestValues('GET', 'app.example.com', '/ops-agent/v1/health', '', $headers['Content-Digest'], 'Ann', 'totp:1700000000');

    expect($p)->not->toBeNull()
        ->and($p?->components)->toBe([...HttpMessageSignature::RequestComponents, HttpMessageSignature::OperatorComponent, HttpMessageSignature::StepUpComponent])
        ->and(HttpMessageSignature::verify($key->publicKey, $p, $values, (string) $bytes))->toBeTrue();

    $tampered = HttpMessageSignature::requestValues('GET', 'app.example.com', '/ops-agent/v1/health', '', $headers['Content-Digest'], 'Ann', 'totp:1700000001');

    expect(HttpMessageSignature::verify($key->publicKey, $p, $tampered, (string) $bytes))->toBeFalse();
});

it('signs no step-up component without a claim', function () use ($rfcKey): void {
    $headers = HttpMessageSignature::signRequest($rfcKey(), 'GET', 'https://app.example.com/ops-agent/v1/health', '', operator: 'Ann');

    expect($headers)->not->toHaveKey('Ops-Step-Up')
        ->and($headers['Signature-Input'])->not->toContain('ops-step-up');
});

it('refuses a malformed step-up claim before signing', function (string $claim) use ($rfcKey): void {
    HttpMessageSignature::signRequest($rfcKey(), 'GET', 'https://app.example.com/ops-agent/v1/health', '', operator: 'Ann', stepUp: $claim);
})->throws(InvalidArgumentException::class)->with(['TOTP:1', 'totp:', 'totp:12a', 'a-b:1']);

it('refuses a step-up claim without an operator', function () use ($rfcKey): void {
    HttpMessageSignature::signRequest($rfcKey(), 'GET', 'https://app.example.com/ops-agent/v1/health', '', operator: null, stepUp: 'totp:1');
})->throws(InvalidArgumentException::class);

it('keeps the step-up window in sync with the console', function (): void {
    expect(HttpMessageSignature::StepUpMaxAgeSeconds)->toBe(StepUp::MaxAgeSeconds);
});
