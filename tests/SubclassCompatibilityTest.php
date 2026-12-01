<?php

use LireinCore\YMLParser\YML;
use LireinCore\YMLParser\ValidationException;

spl_autoload_register(function ($class) {
    $prefix = 'LireinCore\\YMLParser\\';
    if (0 === strpos($class, $prefix)) {
        require dirname(__DIR__) . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    }
});

class ExistingYmlSubclass extends YML
{
    public $calls = 0;

    // This subclass owns names that did not exist in the original parser.
    private $opened = 'subclass opened state';
    private $exhausted = 'subclass exhausted state';
    private $xmlErrors = 'subclass errors';
    private $containers = 'subclass containers';
    private $warnings = 'subclass warnings';
    private $strictValidation = 'subclass validation';

    private function withXmlErrors()
    {
        return $this->xmlErrors;
    }

    public function subclassState()
    {
        return [$this->opened, $this->exhausted, $this->withXmlErrors(), $this->containers,
            $this->warnings, $this->strictValidation];
    }

    public function parse($uri, $schema = true)
    {
        $this->calls++;
        return parent::parse($uri, $schema);
    }
}

$file = tempnam(sys_get_temp_dir(), 'yml-subclass-');
$xml = '<yml_catalog date="2026-11-30 12:00"><shop><name>Test</name><company>Test</company>'
    . '<url>https://example.test</url><currencies><currency id="UAH" rate="1"/></currencies>'
    . '<categories><category id="1">Test</category></categories><offers>'
    . '<offer id="001"><name>Product</name><price>100</price><currencyId>UAH</currencyId>'
    . '<categoryId>1</categoryId></offer></offers></shop></yml_catalog>';
try {
    file_put_contents($file, $xml);
    $parser = new ExistingYmlSubclass();
    $initialState = $parser->subclassState();
    foreach ([false, true, dirname(__DIR__) . '/yml-catalog-extended.xsd'] as $schema) {
        $parser->parse($file, $schema);
        if (1 !== count(iterator_to_array($parser->getOffers()))) {
            throw new RuntimeException('Existing subclass lost products');
        }
    }
    if (3 !== $parser->calls || 2 !== (new ReflectionMethod(YML::class, 'parse'))->getNumberOfParameters()) {
        throw new RuntimeException('Existing parse signature changed');
    }
    file_put_contents($file, str_replace('<name>Test</name>', '<name>Test</name><unexpected>invalid</unexpected>', $xml));
    try {
        $parser->parse($file);
        throw new LogicException('Default validation became permissive');
    } catch (ValidationException $error) {
    }
    $parser->setStrictValidation(false);
    $parser->parse($file);
    if (1 !== count(iterator_to_array($parser->getOffers())) || [] === $parser->getWarnings()) {
        throw new RuntimeException('Subclass compatibility mode failed');
    }
    $parser->setStrictValidation(true);
    try {
        $parser->parse($file);
        throw new LogicException('Cannot restore strict validation on subclass');
    } catch (ValidationException $error) {
    }
    if ($initialState !== $parser->subclassState()) {
        throw new RuntimeException('Parent parser changed the subclass state');
    }
    echo "6 subclass scenarios passed\n";
} finally {
    unlink($file);
}
