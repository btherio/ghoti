<?php
if(PHP_SAPI !== 'cli'){ http_response_code(404); exit; }
chdir(dirname(__DIR__));
require_once 'ghoti.php';
require_once 'mod/gallery/gallery.async.php';
require_once 'mod/login/login.async.php';
$fixture = sys_get_temp_dir().'/ghoti-settings-'.bin2hex(random_bytes(8));
mkdir($fixture, 0700);
ghoti::$ghotiLog = $fixture.'/test.log';
ghoti::$settingsFile = '.gallery-settings-'.bin2hex(random_bytes(8)).'.json';
function requireSaved($result){
	if($result !== true){ throw new RuntimeException('Permission save failed'); }
}
try{
	$throttle = new login_throttle($fixture.'/limits.json');
	if(!method_exists($throttle, 'takeSlot')){ throw new RuntimeException('Missing atomic upload budget'); }
	for($i = 1; $i <= 31; $i++){
		if($throttle->takeSlot('gallery-upload:1', 30, 3600) !== ($i <= 30)){
			throw new RuntimeException('Incorrect 30-attempt limit');
		}
	}
	if(!$throttle->takeSlot('gallery-upload:2', 30, 3600)){ throw new RuntimeException('Shared upload budget'); }
	$first = array('galleryId'=>1, 'createdAt'=>123);
	$second = array('galleryId'=>2, 'createdAt'=>456);
	requireSaved(gallery_set_members($first, true));
	$stale = ghoti::$galleryUserUploads;
	requireSaved(gallery_set_members($first, false));
	// A second request loaded before the revocation, saving after it.
	ghoti::$galleryUserUploads = $stale;
	requireSaved(gallery_set_members($second, true));
	if(gallery_members_enabled($first) || !gallery_members_enabled($second)){
		throw new RuntimeException('An overlapping update restored revoked access');
	}
	ghoti::$galleryUserUploads = $stale;
	requireSaved(ghoti::saveSettings(array('allowRegister'=>false)));
	if(gallery_members_enabled($first) || !gallery_members_enabled($second)){
		throw new RuntimeException('A settings save replaced gallery permissions');
	}
	echo "PASS: stale requests cannot overwrite another gallery permission\n";
}finally{
	@unlink(ghoti::settingsPath());
	@unlink($fixture.'/limits.json');
	@unlink($fixture.'/test.log');
	rmdir($fixture);
}
