<?php
if (PHP_SAPI !== 'cli') exit;
require_once __DIR__.'/../class/jpsunprojectdelegation.class.php';
function isModEnabled($module) {return $GLOBALS['modules'][$module] ?? false;}
function dol_include_once($path) {return false;}
function checkOwner(bool $expected): void
{
	if (JpsunProjectDelegation::active() !== $expected) throw new RuntimeException('Unexpected project owner');
}
$modules = array('project'=>true, 'lmdbadvancedplanning'=>true);
checkOwner(false);
if (PHP_SAPI === 'cli') {
	class LmdbProjectWorkflowConfig
	{
		public static bool $ready = false;
		public static function readyForHandover(): bool {return self::$ready;}
	}
}
checkOwner(false);
LmdbProjectWorkflowConfig::$ready = true;
checkOwner(true);
$modules['lmdbadvancedplanning'] = false;
checkOwner(false);
echo "Delegation OK\n";
