<?php


$maintenance=is_file(
    $root.'/config'.'/maintenance.flag'
);

$regDisabled=is_file(
    $root.'/config'.'/registrations-disabled.flag'
);

?>
<div class="card mc-settings-card">
<form method="post">

<p>
<strong>Server branding</strong>
</p>

<p class="muted">
This name replaces the visible server logo on the public pages and player music dashboard. MuchoCore attribution stays in the footer.
</p>

<label for="mcServerName" class="mc-field-label">Server name</label>
<input
 type="text"
 id="mcServerName"
 name="server_name"
 maxlength="64"
 value="<?=h($branding['server_name'])?>"
 placeholder="My GDPS"
 style="width:min(520px,100%)"
>

<div class="mc-settings-fields">
 <div>
  <label for="mcServerBy" class="mc-field-label">Server by</label>
  <input
   type="text"
   id="mcServerBy"
   name="server_by_name"
   maxlength="64"
   value="<?=h($branding['server_by_name'] ?? '')?>"
   placeholder="Your nickname"
   style="width:100%"
  >
 </div>
 <div>
  <label for="mcSocialUrl" class="mc-field-label">Social/profile URL</label>
  <input
   type="url"
   id="mcSocialUrl"
   name="social_url"
   maxlength="512"
   value="<?=h($branding['social_url'] ?? '')?>"
   placeholder="https://discord.gg/..."
   style="width:100%"
  >
 </div>
</div>

<div class="muted small" style="margin:-6px 0 18px">
Shown in the public footer as <b>Server by</b>. Leave both fields empty to hide the credit.
</div>

<div class="mc-settings-preview" role="group" aria-label="Branding preview">
 <span class="mc-settings-preview-label">Preview</span>
 <strong><?=h($branding['server_name'])?></strong>
 <span class="mc-settings-preview-suffix">Control</span>
</div>
<input type="hidden" name="csrf" value="<?=csrf()?>">
<input type="hidden" name="action" value="settings-save">
<input type="hidden" name="return" value="settings">

<p>
<label>
<input
 type="checkbox"
 name="maintenance"
 <?=$maintenance?'checked':''?>
>
Maintenance mode
</label>
</p>

<p>
<label>
<input
 type="checkbox"
 name="registrations_disabled"
 <?=$regDisabled?'checked':''?>
>
Disable new registrations
</label>
</p>

<button>Apply</button>
</form>
</div>
<?php
