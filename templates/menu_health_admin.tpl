{strip}
<ul class="{$packageMenuClass}">
	<li><a class="item" href="{$smarty.const.KERNEL_PKG_URL}admin/index.php?page=health">{tr}Health Settings{/tr}</a></li>
	<li><a class="item" href="{$smarty.const.HEALTH_PKG_URL}import/load_healthforyou.php">{tr}Import HealthForYou Export{/tr}</a></li>
	<li><a class="item" href="{$smarty.const.HEALTH_PKG_URL}import/load_samsung.php">{tr}Import Samsung Health Export{/tr}</a></li>
	<li><a class="item" href="{$smarty.const.HEALTH_PKG_URL}import/rebuild_hr_derived.php">{tr}Rebuild PULSE + RAISEDHR{/tr}</a></li>
	<li><a class="item" href="{$smarty.const.HEALTH_PKG_URL}admin/ecg_status.php">{tr}ECG Recordings{/tr}</a></li>
	<li><a class="item" href="{$smarty.const.HEALTH_PKG_URL}admin/legacy_imports.php">{tr}Legacy Individual Imports{/tr}</a></li>
</ul>
{/strip}
