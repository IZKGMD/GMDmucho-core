<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/src/Account/Gjp2Credential.php';

use MuchoCore\Account\Gjp2Credential;

function checkCredential(bool $ok, string $label): void
{
    if (!$ok) {
        throw new RuntimeException($label);
    }
    echo "PASS $label\n";
}

$modern = '1a1f6a7cbec30838efba53807ddbaa098b41018d';
$legacy = '8083523cd70c670176dc042b189128b424822278';
$spaced = '68b2b4dc0e64b4ad799c619044a1668fcffb54f4';
$modernHash = password_hash($modern, PASSWORD_BCRYPT, ['cost' => 4]);
$legacyHash = password_hash($legacy, PASSWORD_BCRYPT, ['cost' => 4]);
$spacedHash = password_hash($spaced, PASSWORD_BCRYPT, ['cost' => 4]);
checkCredential(Gjp2Credential::derive('modern-gjp2-password') === $modern, 'fixed native GJP2 vector');
checkCredential(Gjp2Credential::derive('  exact GD password  ') === $spaced, 'fixed vector preserves spaces');
checkCredential(Gjp2Credential::matchesPassword('modern-gjp2-password', $modernHash), 'native GJP2 derivation');
checkCredential(Gjp2Credential::matchesPassword('legacy-password', $legacyHash), 'historical GJP2 derivation');
checkCredential(Gjp2Credential::matchesPassword('  exact GD password  ', $spacedHash), 'exact password bytes');
checkCredential(!Gjp2Credential::matchesPassword('exact GD password', $spacedHash), 'trimmed password rejected');
checkCredential(!Gjp2Credential::matchesPassword('wrong', $modernHash), 'wrong password rejected');
checkCredential(!Gjp2Credential::matchesPassword($modern, $modernHash), 'precomputed GJP2 is not a plain password');
checkCredential(!Gjp2Credential::matchesPassword('', $modernHash), 'empty password rejected');
checkCredential(!Gjp2Credential::matchesPassword('password', ''), 'empty stored hash rejected');
checkCredential(Gjp2Credential::canHashNewPassword(str_repeat('a', 72)), '72-byte boundary accepted');
checkCredential(!Gjp2Credential::canHashNewPassword(str_repeat('a', 73)), '73-byte password rejected');
checkCredential(Gjp2Credential::canHashNewPassword(str_repeat("\xc3\xa9", 36)), '72-byte UTF-8 accepted');
checkCredential(!Gjp2Credential::canHashNewPassword(str_repeat("\xc3\xa9", 37)), '74-byte UTF-8 rejected');
checkCredential(!Gjp2Credential::canHashNewPassword("bad\0password"), 'NUL rejected');
checkCredential(!Gjp2Credential::canHashNewPassword(''), 'empty new password rejected');
checkCredential(Gjp2Credential::canHashNewPassword('  pass  '), 'boundary spaces allowed');
echo "MUCHOCORE_GJP2_CREDENTIAL_OK\n";
