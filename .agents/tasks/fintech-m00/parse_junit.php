<?php
// Parse a PHPUnit JUnit XML file and print failed testcase names as "FQCN::method".
// Usage: php parse_junit.php <junit.xml> [--raw]
// --raw keeps the full PHPUnit name attribute (incl. "with data set #N"); default strips it.

$file = $argv[1] ?? '';
$raw = in_array('--raw', $argv, true);
if ($file === '' || ! is_file($file)) {
    fwrite(STDERR, "usage: php parse_junit.php <junit.xml> [--raw]\n");
    exit(2);
}
$xml = simplexml_load_file($file);
if ($xml === false) {
    fwrite(STDERR, "could not parse $file\n");
    exit(2);
}

$failed = [];
foreach ($xml->xpath('//testcase') as $tc) {
    $hasFail = (count($tc->failure) > 0) || (count($tc->error) > 0);
    if (! $hasFail) {
        continue;
    }
    $class = (string) $tc['class'];
    $name = (string) $tc['name'];
    if (! $raw && preg_match('/^(.+?)\s+with data set/', $name, $m)) {
        $name = $m[1];
    }
    if ($class === '') {
        // Some PHPUnit layouts put class on the parent testsuite; fall back to file.
        $class = (string) $tc['file'];
    }
    $failed[] = $class . '::' . $name;
}
$failed = array_values(array_unique($failed));
fwrite(STDOUT, implode("\n", $failed) . "\n");
fprintf(STDERR, "failed-count=%d\n", count($failed));
