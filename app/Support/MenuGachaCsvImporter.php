<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

class MenuGachaCsvImporter
{
    private const MAX_FILE_SIZE_BYTES = 2_097_152;

    private const MAX_FLAGS = 50;

    private const MAX_ITEMS = 1_000;

    private const MAX_PRICE = '4294967295';

    /**
     * @return array{
     *     flags: list<string>,
     *     items: list<array{name: string, price: int, flag_names: list<string>}>
     * }
     */
    public function parse(UploadedFile $file): array
    {
        $contents = $file->get();

        if (strlen($contents) > self::MAX_FILE_SIZE_BYTES) {
            $this->reject('CSVファイルは2MB以下にしてください。');
        }

        if (! mb_check_encoding($contents, 'UTF-8')) {
            if (! mb_check_encoding($contents, 'SJIS-win')) {
                $this->reject('CSVファイルはUTF-8またはShift_JIS形式にしてください。');
            }

            $contents = mb_convert_encoding($contents, 'UTF-8', 'SJIS-win');
        }

        $stream = fopen('php://temp', 'r+');

        if ($stream === false) {
            $this->reject('CSVファイルを読み込めませんでした。');
        }

        try {
            fwrite($stream, $contents);
            rewind($stream);

            $header = fgetcsv($stream, null, ',', '"', '');

            if (! is_array($header)) {
                $this->reject('CSVファイルにヘッダー行がありません。');
            }

            $header = array_map(
                static fn (mixed $value): string => is_string($value) ? trim($value) : '',
                $header,
            );

            if (isset($header[0]) && str_starts_with($header[0], "\xEF\xBB\xBF")) {
                $header[0] = trim(substr($header[0], 3));
            }

            if (count($header) < 2 || $header[0] !== 'menu' || $header[1] !== 'price') {
                $this->reject('CSVのヘッダーは「menu,price,フラグ名...」にしてください。');
            }

            $flagNames = array_slice($header, 2);

            if (count($flagNames) > self::MAX_FLAGS) {
                $this->reject('フラグ列は50個までにしてください。');
            }

            $normalizedFlagNames = [];

            foreach ($flagNames as $flagName) {
                if ($flagName === '' || mb_strlen($flagName, 'UTF-8') > 255) {
                    $this->reject('フラグ名は1〜255文字で入力してください。');
                }

                $normalizedFlagName = mb_strtolower($flagName, 'UTF-8');

                if (in_array($normalizedFlagName, ['menu', 'price'], true) || in_array($normalizedFlagName, $normalizedFlagNames, true)) {
                    $this->reject('フラグ名は重複しないようにしてください。');
                }

                $normalizedFlagNames[] = $normalizedFlagName;
            }

            $items = [];
            $rowNumber = 1;

            while (($row = fgetcsv($stream, null, ',', '"', '')) !== false) {
                $rowNumber++;

                $values = array_map(
                    static fn (mixed $value): string => is_string($value) ? trim($value) : '',
                    $row,
                );

                if (count(array_filter($values, static fn (string $value): bool => $value !== '')) === 0) {
                    continue;
                }

                if (count($values) !== count($header)) {
                    $this->reject("CSVの{$rowNumber}行目の列数がヘッダーと一致しません。");
                }

                foreach ($values as $value) {
                    if (! mb_check_encoding($value, 'UTF-8')) {
                        $this->reject("CSVの{$rowNumber}行目に不正な文字コードがあります。");
                    }
                }

                $itemName = $values[0];

                if ($itemName === '' || mb_strlen($itemName, 'UTF-8') > 255) {
                    $this->reject("CSVの{$rowNumber}行目のメニュー名は1〜255文字で入力してください。");
                }

                $priceValue = $values[1];

                if (preg_match('/\A\d{1,10}\z/', $priceValue) !== 1) {
                    $this->reject("CSVの{$rowNumber}行目の価格は0以上の整数で入力してください。");
                }

                $normalizedPrice = ltrim($priceValue, '0');
                $normalizedPrice = $normalizedPrice === '' ? '0' : $normalizedPrice;

                if (strlen($normalizedPrice) > strlen(self::MAX_PRICE)
                    || (strlen($normalizedPrice) === strlen(self::MAX_PRICE) && strcmp($normalizedPrice, self::MAX_PRICE) > 0)) {
                    $this->reject("CSVの{$rowNumber}行目の価格が上限を超えています。");
                }

                $itemFlagNames = [];

                foreach ($flagNames as $index => $flagName) {
                    $flagValue = $values[$index + 2];

                    if (! in_array($flagValue, ['0', '1'], true)) {
                        $this->reject("CSVの{$rowNumber}行目のフラグは0または1で入力してください。");
                    }

                    if ($flagValue === '1') {
                        $itemFlagNames[] = $flagName;
                    }
                }

                if (count($items) >= self::MAX_ITEMS) {
                    $this->reject('CSVに登録できるメニューは1,000件までです。');
                }

                $items[] = [
                    'name' => $itemName,
                    'price' => (int) $normalizedPrice,
                    'flag_names' => $itemFlagNames,
                ];
            }

            if ($items === []) {
                $this->reject('CSVにメニューのデータ行がありません。');
            }

            return ['flags' => $flagNames, 'items' => $items];
        } finally {
            fclose($stream);
        }
    }

    private function reject(string $message): never
    {
        throw ValidationException::withMessages(['csv_file' => $message]);
    }
}
