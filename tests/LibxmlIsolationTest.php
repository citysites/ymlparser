<?php

use LireinCore\YMLParser\YML;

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
                $parser = new YML();
                $parser->parse($file, $schema);
                $generator = $parser->getOffers();
                $count = 0;
                $expectedMode = $callerMode;
                foreach ($generator as $product) {
                    checkLibxmlIsolation($expectedMode === libxml_use_internal_errors(), 'Caller mode changed at yield');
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
                }
                unset($generator);
                checkLibxmlIsolation(('early stop' === $case ? 1 : 2) === $count, 'Valid YML lost products');
                checkLibxmlIsolation($expectedMode === libxml_use_internal_errors(), 'Caller mode changed on close');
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
    echo $passed . " libxml isolation scenarios passed\n";
} finally {
    unlink($file);
    unlink($brokenFile);
    libxml_clear_errors();
    libxml_use_internal_errors($previousMode);
}
