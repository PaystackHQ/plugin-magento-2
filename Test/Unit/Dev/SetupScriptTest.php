<?php

namespace Pstk\Paystack\Test\Unit\Dev;

use PHPUnit\Framework\TestCase;
use Pstk\Paystack\Test\Unit\Fixture\RestrictedKeys;

/**
 * Runs a copy of dev/setup.sh beside a made-up .env, with a stub as the only command on PATH.
 */
class SetupScriptTest extends TestCase
{
    private const SOURCE = __DIR__ . '/../../../dev/';

    private const MAGE = '<compose><exec><--user><www-data><magento><php><bin/magento>';

    private const STUB = <<<'SH'
#!/bin/bash
line=""
for argument in "$@"; do line="$line<$argument>"; done
printf '%s\n' "$line" >> "$STUB_LOG"
if [ -n "$STUB_REFUSE" ]; then
    case "$line" in *"<config:set><$STUB_REFUSE>"*) echo "stub refusal" >&2; exit 1 ;; esac
fi
SH;

    /** @var string */
    private $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/pstk-setup-' . bin2hex(random_bytes(8));
        mkdir($this->directory . '/bin', 0700, true);
        copy(self::SOURCE . 'setup.sh', $this->directory . '/setup.sh');
        file_put_contents($this->directory . '/bin/docker', self::STUB);
        chmod($this->directory . '/bin/docker', 0700);
    }

    protected function tearDown(): void
    {
        unlink($this->directory . '/bin/docker');
        rmdir($this->directory . '/bin');
        // Whatever is left, including a file the script should not have written.
        foreach (new \FilesystemIterator($this->directory) as $file) {
            unlink($file->getPathname());
        }
        rmdir($this->directory);
    }

    /**
     * @return array<string, string>
     */
    private static function values(): array
    {
        return [
            'PAYSTACK_TEST_RK' => RestrictedKeys::punctuated(),
            'PAYSTACK_TEST_WHSEC' => 'whsec_' . 'a$(touch executed)&;|<> b',
        ];
    }

    /**
     * @param array<string, string> $values
     * @return string[]
     */
    private static function lines(array $values): array
    {
        $lines = [];
        foreach ($values as $name => $value) {
            $lines[] = $name . "='" . $value . "'";
        }

        return $lines;
    }

    /**
     * @param string|null $env    Contents of .env, or null for no file
     * @param string      $refuse Config path whose config:set fails
     * @return array{status: int, output: string, errors: string, calls: string[]}
     */
    private function runScript(?string $env, string $refuse = ''): array
    {
        if ($env !== null) {
            file_put_contents($this->directory . '/.env', $env);
        }
        $process = proc_open(
            ['/bin/bash', 'setup.sh'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->directory,
            [
                'PATH' => $this->directory . '/bin',
                'STUB_LOG' => $this->directory . '/calls',
                'STUB_REFUSE' => $refuse,
            ]
        );
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        $status = proc_close($process);
        $calls = $this->directory . '/calls';

        return [
            'status' => $status,
            'output' => $output,
            'errors' => $errors,
            'calls' => file_exists($calls) ? file($calls, FILE_IGNORE_NEW_LINES) : [],
        ];
    }

    private static function save(string $field, string $value): string
    {
        return self::MAGE . '<config:set><payment/pstk_paystack/' . $field . '><' . $value . '>';
    }

    private function assertStoppedBeforeDocker(array $result, string $error): void
    {
        $this->assertSame(1, $result['status']);
        $this->assertSame($error . "\n", $result['errors']);
        $this->assertSame('', $result['output']);
        $this->assertSame([], $result['calls']);
    }

    public function testMissingEnvFileStopsWithAnExplanation(): void
    {
        $this->assertStoppedBeforeDocker(
            $this->runScript(null),
            'ERROR: .env not found. Copy .env.example to .env and fill it in.'
        );
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function unsetProvider(): array
    {
        $cases = [];
        foreach (array_keys(self::values()) as $name) {
            foreach (['absent', 'empty', 'placeholder'] as $state) {
                $cases[$name . ' ' . $state] = [$name, $state];
            }
        }

        return $cases;
    }

    /**
     * @dataProvider unsetProvider
     */
    public function testUnsetValueIsNamed(string $name, string $state): void
    {
        $lines = self::lines(array_diff_key(self::values(), [$name => '']));
        if ($state === 'empty') {
            $lines[] = $name . "=''";
        }
        if ($state === 'placeholder') {
            // The line exactly as the example file ships it.
            $example = preg_grep('/\A' . $name . '=/', file(self::SOURCE . '.env.example', FILE_IGNORE_NEW_LINES));
            $this->assertCount(1, $example);
            $lines[] = reset($example);
        }

        $this->assertStoppedBeforeDocker($this->runScript(implode("\n", $lines)), "ERROR: set $name in .env");
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function unparseableProvider(): array
    {
        $value = 'rk_' . 'test_' . 'unparsed';

        return [
            'unquoted' => ["PAYSTACK_TEST_RK=$value"],
            'double quoted' => ["PAYSTACK_TEST_RK=\"$value\""],
            'quote inside' => ["PAYSTACK_TEST_RK='$value'more'"],
            'unterminated' => ["PAYSTACK_TEST_RK='$value"],
            'trailing comment' => ["PAYSTACK_TEST_RK='$value' # note"],
            'exported' => ["export PAYSTACK_TEST_RK='$value'"],
            'indented' => ["  PAYSTACK_TEST_RK='$value'"],
            'spaced' => ["PAYSTACK_TEST_RK = '$value'"],
        ];
    }

    /**
     * @dataProvider unparseableProvider
     */
    public function testUnparseableLineStopsWithoutPrintingIt(string $line): void
    {
        $lines = self::lines(self::values());
        $lines[] = $line;

        $result = $this->runScript(implode("\n", $lines) . "\n");

        $this->assertStoppedBeforeDocker(
            $result,
            "ERROR: in .env, write PAYSTACK_TEST_RK='...' with no single quote inside the value and nothing else on "
            . 'the line'
        );
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function lineEndingProvider(): array
    {
        return ['LF' => ["\n"], 'CRLF' => ["\r\n"]];
    }

    /**
     * @dataProvider lineEndingProvider
     */
    public function testValuesArriveIntactAndCredentialsAreSavedLast(string $ending): void
    {
        $values = self::values();
        $other = [
            "# PAYSTACK_TEST_RK=commented",
            "PAYSTACK_TEST_RK_OLD=unquoted",
            'UNRELATED=$(echo > executed)',
            'echo > executed',
        ];

        // No newline after the last line.
        $result = $this->runScript(implode($ending, array_merge($other, self::lines($values))));

        $this->assertSame(0, $result['status'], $result['errors']);
        $this->assertSame('', $result['errors']);
        $this->assertFileDoesNotExist($this->directory . '/executed');
        $this->assertSame([], preg_grep('~public_key~', $result['calls']));
        $this->assertSame(
            [
                self::save('test_webhook_secret', $values['PAYSTACK_TEST_WHSEC']),
                self::save('test_secret_key', $values['PAYSTACK_TEST_RK']),
                self::MAGE . '<cache:flush>',
            ],
            array_slice($result['calls'], -3)
        );
        $this->assertCount(1, preg_grep('~test_secret_key~', $result['calls']));
        $this->assertStringNotContainsString($values['PAYSTACK_TEST_RK'], $result['output']);
        $this->assertStringNotContainsString($values['PAYSTACK_TEST_WHSEC'], $result['output']);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function leftoverPublicKeyProvider(): array
    {
        $value = RestrictedKeys::publicKey();

        return [
            'well formed' => ["PAYSTACK_TEST_PK='$value'"],
            'unquoted' => ["PAYSTACK_TEST_PK=$value"],
        ];
    }

    /**
     * @dataProvider leftoverPublicKeyProvider
     */
    public function testPublicKeyLeftInEnvFileIsIgnored(string $line): void
    {
        $lines = self::lines(self::values());
        $lines[] = $line;

        $result = $this->runScript(implode("\n", $lines) . "\n");

        $this->assertSame(0, $result['status'], $result['errors']);
        $this->assertSame('', $result['errors']);
        $this->assertStringNotContainsString(RestrictedKeys::publicKey(), $result['output']);
        $this->assertSame([], preg_grep('~public_key|' . RestrictedKeys::publicKey() . '~', $result['calls']));
    }

    public function testExampleEnvFileNamesOnlyTheKeyAndTheSigningSecret(): void
    {
        preg_match_all('/^(PAYSTACK_\w+)=/m', file_get_contents(self::SOURCE . '.env.example'), $matches);

        $this->assertSame(['PAYSTACK_TEST_RK', 'PAYSTACK_TEST_WHSEC'], $matches[1]);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: int}>
     */
    public static function refusedSaveProvider(): array
    {
        return [
            'signing secret' => ['test_webhook_secret', 'PAYSTACK_TEST_WHSEC', 0],
            'restricted key' => ['test_secret_key', 'PAYSTACK_TEST_RK', 1],
        ];
    }

    /**
     * @dataProvider refusedSaveProvider
     */
    public function testRefusedSaveFailsAfterTheStoreIsSetUp(string $field, string $name, int $keySaves): void
    {
        $values = self::values();

        $result = $this->runScript(implode("\n", self::lines($values)), 'payment/pstk_paystack/' . $field);

        $this->assertSame(1, $result['status']);
        $this->assertSame(
            "stub refusal\n"
            . "ERROR: $name was not saved; see the message above. Any value saved earlier is still in use.\n"
            . "Fix it in .env, then run bash setup.sh again.\n",
            $result['errors']
        );
        $this->assertStringNotContainsString($values[$name], $result['output']);
        $this->assertStringNotContainsString('Setup complete', $result['output']);
        $this->assertContains(self::MAGE . '<indexer:reindex>', $result['calls']);
        $this->assertSame(
            [self::save($field, $values[$name]), self::MAGE . '<cache:flush>'],
            array_slice($result['calls'], -2)
        );
        $this->assertCount(
            $keySaves,
            preg_grep('~<config:set><payment/pstk_paystack/test_secret_key>~', $result['calls'])
        );
    }
}
