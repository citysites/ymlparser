<?php

use LireinCore\YMLParser\YML;
use LireinCore\YMLParser\ValidationException;

spl_autoload_register(function ($class) {
    $prefix = 'LireinCore\\YMLParser\\';
    if (0 === strpos($class, $prefix)) {
        require dirname(__DIR__) . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    }
});

function checkLibxmlIsolation($condition, $message)
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$prefix = '<yml_catalog date="2026-11-30 12:00"><shop><name>Test</name><company>Test</company>'
    . '<url>https://example.test</url><currencies><currency id="UAH" rate="1"/></currencies>'
    . '<categories><category id="1">Test</category></categories><offers>';
$offer = '<offer id="%s"><name>Product</name><price>100</price><currencyId>UAH</currencyId>'
    . '<categoryId>1</categoryId></offer>';
$valid = $prefix . sprintf($offer, 'one') . sprintf($offer, 'two') . '</offers></shop></yml_catalog>';
$file = tempnam(sys_get_temp_dir(), 'yml-libxml-');
$brokenFile = tempnam(sys_get_temp_dir(), 'yml-libxml-broken-');
file_put_contents($brokenFile, '<unrelated>');
$previousMode = libxml_use_internal_errors();
$passed = 0;
try {
    foreach ([false, true, dirname(__DIR__) . '/yml-catalog-extended.xsd'] as $schema) {
        foreach ([false, true] as $callerMode) {
            foreach (['foreign XML', 'caller clears errors', 'nested parser', 'nested invalid parser',
                'mode change', 'early stop'] as $case) {
                libxml_clear_errors();
                libxml_use_internal_errors($callerMode);
                file_put_contents($file, $valid);
                if ($callerMode) {
                    checkLibxmlIsolation(false === simplexml_load_string('<before-parse>'), 'Foreign XML should fail');
                }
                $beforeParse = libxml_get_errors();
                $parser = new YML();
                $parser->parse($file, $schema);
                checkLibxmlIsolation($beforeParse == libxml_get_errors(), 'Parser cleared caller errors before parse');
                $generator = $parser->getOffers();
                $count = 0;
                $expectedMode = $callerMode;
                $expectedErrors = $beforeParse;
                foreach ($generator as $product) {
                    checkLibxmlIsolation($expectedMode === libxml_use_internal_errors(), 'Caller mode changed at yield');
                    checkLibxmlIsolation($expectedErrors == libxml_get_errors(), 'Reader changed caller errors before yield');
                    $count++;
                    if ('early stop' === $case) {
                        break;
                    }
                    if ('mode change' === $case) {
                        $expectedMode = !$expectedMode;
                        libxml_use_internal_errors($expectedMode);
                    } elseif ('nested parser' === $case) {
                        $nested = new YML();
                        $nested->parse($file, $schema);
                        checkLibxmlIsolation(2 === count(iterator_to_array($nested->getOffers())), 'Nested parser failed');
                    } elseif ('nested invalid parser' === $case) {
                        $nested = new YML();
                        try {
                            $nested->parse($brokenFile, $schema);
                            throw new LogicException('Nested parser accepted broken XML');
                        } catch (RuntimeException $error) {
                        }
                    } else {
                        checkLibxmlIsolation(false === @simplexml_load_string('<unrelated>'), 'Foreign XML should fail');
                        if ('caller clears errors' === $case) {
                            libxml_clear_errors();
                        }
                    }
                    $expectedErrors = libxml_get_errors();
                }
                unset($generator);
                checkLibxmlIsolation(('early stop' === $case ? 1 : 2) === $count, 'Valid YML lost products');
                checkLibxmlIsolation($expectedMode === libxml_use_internal_errors(), 'Caller mode changed on close');
                checkLibxmlIsolation($expectedErrors == libxml_get_errors(), 'Closing reader changed caller errors');
                checkLibxmlIsolation([] === $parser->getWarnings(), 'Foreign errors became YML warnings');
                $passed++;
            }
            libxml_use_internal_errors($callerMode);
            file_put_contents($file, str_replace('<name>Test</name>', '<name>Test</name><unexpected>invalid</unexpected>', $valid));
            $parser = new YML();
            $parser->setStrictValidation(false);
            $parser->parse($file, $schema);
            $count = 0;
            foreach ($parser->getOffers() as $product) {
                checkLibxmlIsolation($callerMode === libxml_use_internal_errors(), 'Warning mode leaked libxml state');
                libxml_clear_errors();
                $count++;
            }
            checkLibxmlIsolation(2 === $count, 'Compatibility warning lost a product');
            checkLibxmlIsolation((false !== $schema) === ([] !== $parser->getWarnings()), 'Caller erased parser warnings');
            $passed++;

            file_put_contents($file, $valid);
            $parser->parse($file, $schema);
            file_put_contents($file, $prefix . sprintf($offer, 'one') . '<!--' . str_repeat('padding', 3000)
                . '-->' . sprintf($offer, 'two') . '</offers></shop></yml_catalog><broken');
            try {
                foreach ($parser->getOffers() as $product) {
                    @simplexml_load_string('<unrelated>');
                    libxml_clear_errors();
                }
                throw new LogicException('Caller erased the parser structural error');
            } catch (RuntimeException $error) {
                checkLibxmlIsolation(false !== strpos($error->getMessage(), 'incomplete'), 'Wrong structural error');
                checkLibxmlIsolation($callerMode === libxml_use_internal_errors(), 'Failure changed caller mode');
                $passed++;
            }
        }
    }

    foreach (['parse', 'getOffers'] as $phase) {
        foreach (['broken XML', 'XSD violation'] as $failure) {
            libxml_clear_errors();
            libxml_use_internal_errors(true);
            checkLibxmlIsolation(false === simplexml_load_string('<unrelated><child></unrelated>'), 'Foreign XML should fail');
            $pending = libxml_get_errors();
            $parser = new YML();
            $schema = dirname(__DIR__) . '/yml-catalog-extended.xsd';
            if ('getOffers' === $phase) {
                file_put_contents($file, $valid);
                $parser->parse($file, $schema);
            }
            $damaged = 'broken XML' === $failure
                ? $valid . '<broken'
                : str_replace('<offer id=', '<offer in_stock="unknown" id=', $valid);
            file_put_contents($file, $damaged);
            try {
                if ('parse' === $phase) {
                    $parser->parse($file, $schema);
                } else {
                    iterator_to_array($parser->getOffers());
                }
                throw new LogicException('Reader accepted ' . $failure);
            } catch (RuntimeException $error) {
                if ('broken XML' === $failure) {
                    checkLibxmlIsolation(!$error instanceof ValidationException, 'Structural failure became an XSD failure');
                    checkLibxmlIsolation(false !== strpos($error->getMessage(), 'incomplete'), 'Structural diagnostic missing');
                } else {
                    checkLibxmlIsolation($error instanceof ValidationException, 'Foreign XML was treated as a catalog error');
                    checkLibxmlIsolation(false !== strpos($error->getMessage(), 'in_stock'), 'Underlying XSD error missing');
                }
            }
            checkLibxmlIsolation($pending == array_slice(libxml_get_errors(), 0, count($pending)), 'Reader lost caller errors on failure');
            file_put_contents($file, $valid);
            $parser->parse($file, $schema);
            checkLibxmlIsolation(2 === count(iterator_to_array($parser->getOffers())), 'Pending errors blocked parser reuse');
            checkLibxmlIsolation([] === $parser->getWarnings(), 'Pending parser errors became new warnings');
            $passed++;
        }
    }
    echo $passed . " libxml isolation scenarios passed\n";
} finally {
    unlink($file);
    unlink($brokenFile);
    libxml_clear_errors();
    libxml_use_internal_errors($previousMode);
}
