<?php

namespace App\Services;

use Illuminate\Support\Facades\File;

class PosStateService
{
    public function defaults(): array
    {
        return [
            'silentPrint' => false,
            'printInvoiceOnSale' => true,
            'invoicePrinter' => '',
            'labelPrinter' => '',
            'invoicePrintMode' => 'escpos',
            'labelWidth' => 60,
            'labelHeight' => 40,
            'labelDpi' => 203,
            'labelOffsetX' => 0,
            'labelOffsetY' => 0,
        ];
    }

    public function get(): array
    {
        $path = $this->path();
        if (!File::exists($path)) {
            return $this->defaults();
        }

        try {
            $saved = json_decode(File::get($path), true);
            $merged = array_merge($this->defaults(), is_array($saved) ? $saved : []);
            unset($merged['lastEmail']);
            return $merged;
        } catch (\Throwable) {
            return $this->defaults();
        }
    }

    public function save(array $data): array
    {
        $current = $this->get();
        $merged = array_merge($current, array_intersect_key($data, $this->defaults()));
        if (isset($merged['labelWidth'])) {
            $merged['labelWidth'] = max(10, min(200, (int) $merged['labelWidth']));
        }
        if (isset($merged['labelHeight'])) {
            $merged['labelHeight'] = max(10, min(200, (int) $merged['labelHeight']));
        }
        $merged['labelDpi'] = in_array((int) $merged['labelDpi'], [203, 300], true)
            ? (int) $merged['labelDpi']
            : 203;
        $merged['labelOffsetX'] = (float) $merged['labelOffsetX'];
        $merged['labelOffsetY'] = (float) $merged['labelOffsetY'];
        $merged['silentPrint'] = !empty($merged['silentPrint']);
        $merged['printInvoiceOnSale'] = $merged['printInvoiceOnSale'] !== false;
        $merged['invoicePrintMode'] = $merged['invoicePrintMode'] === 'pixel' ? 'pixel' : 'escpos';
        $merged['invoicePrinter'] = trim((string) $merged['invoicePrinter']);
        $merged['labelPrinter'] = trim((string) $merged['labelPrinter']);
        unset($merged['lastEmail']);

        File::ensureDirectoryExists(dirname($this->path()));
        File::put($this->path(), json_encode($merged, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

        return $merged;
    }

    private function path(): string
    {
        return storage_path('app/private/pos-state.json');
    }
}
