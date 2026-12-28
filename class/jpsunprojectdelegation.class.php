<?php
/** Per-entity handover. Older planning versions defer to JPSUN. */
final class JpsunProjectDelegation
{
	public static function active(): bool
	{
		if (!isModEnabled('lmdbadvancedplanning') || !isModEnabled('project')) {
			return false;
		}
		if (!class_exists('LmdbProjectWorkflowConfig', false)) {
			dol_include_once('/lmdbadvancedplanning/class/projectworkflowconfig.class.php');
		}
		return is_callable(array('LmdbProjectWorkflowConfig', 'readyForHandover'))
			&& LmdbProjectWorkflowConfig::readyForHandover();
	}
}
