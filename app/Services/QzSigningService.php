<?php

namespace App\Services;

use Illuminate\Support\Facades\File;
use RuntimeException;

class QzSigningService
{
    public function certificate(): string
    {
        $this->ensureKeys();

        return File::get($this->certificatePath());
    }

    public function sign(string $request): string
    {
        $this->ensureKeys();

        $privateKey = openssl_pkey_get_private(File::get($this->privateKeyPath()));
        if ($privateKey === false) {
            throw new RuntimeException('تعذر قراءة مفتاح توقيع QZ Tray');
        }

        $signature = '';
        if (!openssl_sign($request, $signature, $privateKey, OPENSSL_ALGO_SHA512)) {
            throw new RuntimeException('تعذر توقيع طلب QZ Tray');
        }

        return base64_encode($signature);
    }

    public function installOverride(): void
    {
        $this->ensureKeys();
        $cert = $this->certificate();

        foreach ($this->qzInstallDirs() as $dir) {
            File::put($dir.DIRECTORY_SEPARATOR.'override.crt', $cert);
            $this->updateProperties($dir.DIRECTORY_SEPARATOR.'qz-tray.properties', $dir.DIRECTORY_SEPARATOR.'override.crt');
        }
    }

    public function ensureKeys(): void
    {
        File::ensureDirectoryExists($this->keyDir());

        if (File::exists($this->certificatePath()) && File::exists($this->privateKeyPath())) {
            return;
        }

        $config = [
            'digest_alg' => 'sha256',
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ];

        $cnf = $this->opensslConfigPath();
        if ($cnf) {
            $config['config'] = $cnf;
        }

        $dn = [
            'countryName' => 'IQ',
            'stateOrProvinceName' => 'Baghdad',
            'localityName' => 'Baghdad',
            'organizationName' => 'Sadad',
            'organizationalUnitName' => 'POS',
            'commonName' => 'Sadad POS',
            'emailAddress' => 'admin@localhost',
        ];

        $privateKey = openssl_pkey_new($config);
        if ($privateKey === false) {
            throw new RuntimeException('تعذر إنشاء مفتاح QZ Tray: '.openssl_error_string());
        }

        $csr = openssl_csr_new($dn, $privateKey, $config);
        if ($csr === false) {
            throw new RuntimeException('تعذر إنشاء شهادة QZ Tray: '.openssl_error_string());
        }

        $cert = openssl_csr_sign($csr, null, $privateKey, 24855, $config);
        if ($cert === false) {
            throw new RuntimeException('تعذر توقيع شهادة QZ Tray: '.openssl_error_string());
        }

        openssl_x509_export($cert, $certOut);
        openssl_pkey_export($privateKey, $keyOut, null, $config);

        File::put($this->certificatePath(), $certOut);
        File::put($this->privateKeyPath(), $keyOut);
    }

    private function updateProperties(string $propertiesPath, string $overridePath): void
    {
        if (!File::exists($propertiesPath)) {
            return;
        }

        $contents = File::get($propertiesPath);
        $line = 'authcert.override=override.crt';

        if (preg_match('/^authcert\\.override=.*$/m', $contents)) {
            $contents = preg_replace('/^authcert\\.override=.*$/m', $line, $contents);
        } else {
            $contents = rtrim($contents)."\n".$line."\n";
        }

        File::put($propertiesPath, $contents);
    }

    private function qzInstallDirs(): array
    {
        return array_values(array_filter([
            getenv('LOCALAPPDATA').DIRECTORY_SEPARATOR.'QZ Tray',
            getenv('ProgramFiles').DIRECTORY_SEPARATOR.'QZ Tray',
            getenv('ProgramFiles(x86)').DIRECTORY_SEPARATOR.'QZ Tray',
        ], fn ($dir) => is_dir($dir)));
    }

    private function keyDir(): string
    {
        return storage_path('app/private/qz');
    }

    public function certificatePath(): string
    {
        return $this->keyDir().DIRECTORY_SEPARATOR.'digital-certificate.txt';
    }

    public function privateKeyPath(): string
    {
        return $this->keyDir().DIRECTORY_SEPARATOR.'private-key.pem';
    }

    private function opensslConfigPath(): ?string
    {
        $candidates = [
            'C:\\php\\extras\\ssl\\openssl.cnf',
            'C:\\Program Files\\Git\\usr\\ssl\\openssl.cnf',
            getenv('OPENSSL_CONF') ?: null,
        ];

        foreach ($candidates as $path) {
            if ($path && is_file($path)) {
                return $path;
            }
        }

        return null;
    }
}
