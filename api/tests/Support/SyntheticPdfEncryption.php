<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Support;

/** Zamčení syntetického PDF standardním šifrováním (ISO 32000-1, 7.6). */
final class SyntheticPdfEncryption
{
    public const ID = 'synteticke-id-01';
    private const PAD = "\x28\xBF\x4E\x5E\x4E\x75\x8A\x41\x64\x00\x4E\x56\xFF\xFA\x01\x08\x2E\x2E\x00\xB6\xD0\x68\x3E\x80\x2F\x0C\xA9\xFE\x64\x53\x69\x7A";

    private readonly string $key;
    private readonly string $dictionary;

    /** @param string $method rc4-40, rc4-128, rc4-v4, aes-128 nebo aes-256 */
    public function __construct(private readonly string $method, string $userPassword = '')
    {
        $owner = str_repeat('O', 32);
        if ($method === 'aes-256') {
            $this->key = random_bytes(32);
            $user = hash('sha256', $userPassword . 'overeni1', true) . 'overeni1klicklic';
            $wrapped = (string) openssl_encrypt($this->key, 'aes-256-cbc', hash('sha256', $userPassword . 'klicklic', true), OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, str_repeat("\0", 16));
            $this->dictionary = '/V 5/R 5/Length 256/O<' . bin2hex(str_repeat('O', 48)) . '>/OE<' . bin2hex($owner) . '>/U<' . bin2hex($user) . '>/UE<' . bin2hex($wrapped)
                . '>/Perms<' . bin2hex(str_repeat('P', 16)) . '>/CF<</StdCF<</CFM/AESV3/AuthEvent/DocOpen/Length 32>>>>/StmF/StdCF/StrF/StdCF';
            return;
        }
        [$version, $revision, $length] = ['rc4-40' => [1, 2, 5], 'rc4-128' => [2, 3, 16], 'rc4-v4' => [4, 4, 16], 'aes-128' => [4, 4, 16]][$method];
        $key = md5(substr($userPassword . self::PAD, 0, 32) . $owner . pack('V', -44 & 0xFFFFFFFF) . self::ID, true);
        for ($i = 0; $i < 50 && $revision > 2; $i++) {
            $key = md5(substr($key, 0, $length), true);
        }
        $this->key = substr($key, 0, $length);
        $user = $revision === 2 ? self::rc4($this->key, self::PAD) : self::rc4($this->key, md5(self::PAD . self::ID, true));
        for ($i = 1; $i <= 19 && $revision > 2; $i++) {
            $user = self::rc4($this->key ^ str_repeat(chr($i), $length), $user);
        }
        $this->dictionary = "/V {$version}/R {$revision}/Length " . 8 * $length . '/O<' . bin2hex($owner) . '>/U<' . bin2hex(str_pad($user, 32, "\0")) . '>'
            . ($version === 4 ? '/CF<</StdCF<</CFM/' . ($method === 'aes-128' ? 'AESV2' : 'V2') . '/AuthEvent/DocOpen/Length 16>>>>/StmF/StdCF/StrF/StdCF' : '');
    }

    public function dictionary(): string
    {
        return '<</Filter/Standard/P -44' . $this->dictionary . '>>';
    }

    /** Zašifruje řetězce a proud objektu; hodnota podpisu (vedle ByteRange) zůstává podle normy čitelná. */
    public function object(int $number, string $object): string
    {
        $stream = null;
        if (preg_match('/^(.*?)\/Length \d+>>\nstream\n(.*)\nendstream$/s', $object, $m) === 1) {
            [, $object, $stream] = $m;
        }
        if (!str_contains($object, '/ByteRange')) {
            $object = (string) preg_replace_callback('/\(([^()]*)\)|(?<!<)<([0-9A-F]*)>(?!>)/',
                fn (array $m): string => '<' . bin2hex($this->encrypt($number, isset($m[2]) ? (string) hex2bin($m[2]) : $m[1])) . '>', $object);
        }
        if ($stream === null) {
            return $object;
        }
        $stream = $this->encrypt($number, $stream);
        return $object . '/Length ' . strlen($stream) . ">>\nstream\n" . $stream . "\nendstream";
    }

    private function encrypt(int $number, string $data): string
    {
        $iv = str_repeat('i', 16);
        if ($this->method === 'aes-256') {
            return $iv . openssl_encrypt($data, 'aes-256-cbc', $this->key, OPENSSL_RAW_DATA, $iv);
        }
        $aes = $this->method === 'aes-128';
        $key = substr(md5($this->key . substr(pack('V', $number), 0, 3) . "\0\0" . ($aes ? 'sAlT' : ''), true), 0, min(16, strlen($this->key) + 5));
        return $aes ? $iv . openssl_encrypt($data, 'aes-128-cbc', $key, OPENSSL_RAW_DATA, $iv) : self::rc4($key, $data);
    }

    private static function rc4(string $key, string $data): string
    {
        $s = range(0, 255);
        for ($i = $j = 0; $i < 256; $i++) {
            $j = ($j + $s[$i] + ord($key[$i % strlen($key)])) % 256;
            [$s[$i], $s[$j]] = [$s[$j], $s[$i]];
        }
        $out = '';
        for ($n = $i = $j = 0; $n < strlen($data); $n++) {
            $i = ($i + 1) % 256;
            $j = ($j + $s[$i]) % 256;
            [$s[$i], $s[$j]] = [$s[$j], $s[$i]];
            $out .= chr(ord($data[$n]) ^ $s[($s[$i] + $s[$j]) % 256]);
        }
        return $out;
    }
}
