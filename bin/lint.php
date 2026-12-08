<?php
$bad = 0; $n = 0;
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($argv[1], FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    if ($f->getExtension() !== 'php') continue;
    $n++;
    $code = file_get_contents($f->getPathname());
    try { token_get_all($code, TOKEN_PARSE); }
    catch (ParseError $e) { $bad++; echo "ERR ", $f->getPathname(), ": ", $e->getMessage(), " line ", $e->getLine(), "\n"; }
}
echo "checked $n, errors $bad\n";
