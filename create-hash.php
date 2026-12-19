<?php
// create-hash.php
require __DIR__ . '/vendor/autoload.php';

// Zadejte heslo, které chcete použít pro testování
$passwordToHash = 'heslo123';

$passwords = new Nette\Security\Passwords();
$hash = $passwords->hash($passwordToHash);

echo "Pro heslo: " . $passwordToHash . "\n";
echo "Vygenerovaný hash pro vložení do databáze je:\n";
echo $hash . "\n";
