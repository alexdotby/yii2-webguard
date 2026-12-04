<?php

/**
 * Тесты WHOIS-фолбэка.
 *
 * Сам вызов whois требует внешнего бинаря, поэтому в тестах он подменяется
 * через подкласс: проверяется разбор вывода и решение true/false/null,
 * а не наличие whois в системе (иначе тест был бы платформозависимым).
 *
 * ВАЖНО (PHP 7.1): вывод whois задаётся heredoc-переменной, потому что
 * закрывающий маркер не может стоять в одной строке с запятой — гибкий
 * heredoc и запятая после маркера появились только в PHP 7.3.
 *
 * @package alexdotby\webguard\tests\Service
 */

namespace alexdotby\webguard\tests\Service;

use alexdotby\webguard\Service\BotVerifier;
use PHPUnit\Framework\TestCase;

class BotVerifierTest extends TestCase
{
    /**
     * @param string|null $whoisOutput
     * @return BotVerifier
     */
    protected function verifierReturning($whoisOutput)
    {
        return new class ($whoisOutput) extends BotVerifier {
            private $output;

            public function __construct($output)
            {
                $this->output = $output;

                parent::__construct();
            }

            public function whois($ip)
            {
                return $this->output;
            }
        };
    }

    public function testExtractsDomainFieldLines()
    {
        $output = <<<'WHOIS'
% Information related to '66.249.64.0/19'

NetRange:       66.249.64.0 - 66.249.95.255
CIDR:           66.249.64.0/19
NetName:        GOOGLE
OrgName:        Google LLC
Comment:        Please see google.com for contact information
Country:        US
WHOIS;

        $joined = implode("\n", (new BotVerifier())->extractDomainLines($output));

        // Строки с известными whois-полями попадают в результат.
        self::assertStringContainsString('netname:', $joined);
        self::assertStringContainsString('netrange:', $joined);

        // Строки с точкой (потенциальный домен) тоже попадают.
        self::assertStringContainsString('google.com', $joined);
    }

    public function testLinesWithoutDomainInfoAreSkipped()
    {
        // 'OrgName' отсутствует в списке полей, а точки в строке нет,
        // поэтому строка отбрасывается — поведение как в Joomla-плагине.
        self::assertSame([], (new BotVerifier())->extractDomainLines("hello\nworld\n"));
        self::assertSame([], (new BotVerifier())->extractDomainLines('OrgName: Google LLC'));
    }

    public function testWhoisVerifyConfirmsAllowedDomain()
    {
        $verifier = $this->verifierReturning("NetName: GOOGLE\nComment: see googlebot.com for details\n");

        self::assertTrue($verifier->whoisVerify('66.249.64.1', ['google.com', 'googlebot.com']));
    }

    public function testWhoisVerifyRejectsForeignDomain()
    {
        $verifier = $this->verifierReturning("NetName: SOMECLOUD\nComment: hosting.example.net\n");

        self::assertFalse($verifier->whoisVerify('203.0.113.10', ['googlebot.com', 'google.com']));
    }

    public function testWhoisVerifyReturnsNullWhenServiceUnavailable()
    {
        // Пустой/недоступный вывод → null (state=2): запрос пропускается
        // с коротким TTL, как в Joomla-плагине.
        self::assertNull($this->verifierReturning(null)->whoisVerify('66.249.64.1', ['googlebot.com']));
        self::assertNull($this->verifierReturning("   \n")->whoisVerify('66.249.64.1', ['googlebot.com']));
    }

    public function testWhoisVerifyReturnsFalseWhenNoDomainLines()
    {
        // Вывод есть, но доменной информации в нём нет → это фейк.
        self::assertFalse($this->verifierReturning("no relevant info here\n")->whoisVerify('1.2.3.4', ['googlebot.com']));
    }

    public function testDnsVerifyRejectsEmptyInput()
    {
        $verifier = new BotVerifier();

        self::assertFalse($verifier->dnsVerify('', ['googlebot.com']));
        self::assertFalse($verifier->dnsVerify('1.2.3.4', []));
    }
}
