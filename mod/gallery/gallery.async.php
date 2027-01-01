<?php
/*
 * gallery.async.php - gallery module async layer.
 *
 * Endpoints + class galleryui in one file, registered through the ghoti async
 * wrapper, mirroring the other modules' layout.
 *
 * Two ways a gallery reaches the page:
 *   - standalone: getGalleryByName() renders the gallery as a full page
 *     (hero header + grid) into #ghotiContent;
 *   - inline:    [gallery:NAME] or [gallery NAME] inside any page body is
 *     expanded by the shortcode handler registered below (see
 *     ghoti_expand_shortcodes() in ghoti.async.php).
 *
 * Uploaded photos and videos are stored under files/gallery/<galleryId>/ with a random
 * name and a strict media whitelist (no PHP, no SVG) - the .htaccess in
 * that folder blocks script execution as a second layer. Member photos are
 * re-encoded. HEIC/HEIF and admin-only TIFF/BMP uploads become JPEGs. Videos
 * keep the original container and codec for download. URL-added photos go
 * through the same scheme validation as links/banners. Server videos are
 * stored as links to static files under files/gallery/videos/.
 */

/* ---------------------------------------------------------------- *
 *  Module constants + shared helpers
 * ---------------------------------------------------------------- */

const GALLERY_MAX_NAME      = 80;
const GALLERY_MAX_TITLE     = 120;
const GALLERY_MAX_DESC      = 500;
const GALLERY_MAX_CAPTION   = 255;
const GALLERY_MAX_UPLOAD    = 12582912;              // 12MB
const GALLERY_VIDEO_DIR     = 'files/gallery/videos/';
const GALLERY_VIDEO_MIME = array(
	'mp4'=>array('video/mp4'), 'm4v'=>array('video/x-m4v','video/mp4'),
	'mov'=>array('video/quicktime'), 'qt'=>array('video/quicktime'), 'webm'=>array('video/webm')
);

// Convert these camera formats to JPEG for consistent browser display.
const GALLERY_HEIF_MIME = array('image/heic','image/heif','image/heic-sequence','image/heif-sequence');
const GALLERY_CAMERA_MIME = array(
	'heic'=>GALLERY_HEIF_MIME, 'heif'=>GALLERY_HEIF_MIME,
	'tif'=>array('image/tiff'), 'tiff'=>array('image/tiff'), 'bmp'=>array('image/bmp','image/x-ms-bmp')
);

//Path to the ImageMagick CLI used to transcode camera image
//uploads to JPEG. False (rather than a missing binary crashing uploads) when
//neither binary is on PATH - convertible formats are then rejected with a
//clear error instead of silently failing.
function gallery_convert_bin(){
	static $bin = null;
	if(!function_exists('shell_exec')){ return false; }
	if($bin === null){
		$bin = false;
		foreach(array('magick','convert') as $candidate){
			$path = trim((string)@shell_exec('command -v '.escapeshellarg($candidate).' 2>/dev/null'));
			if($path !== ''){ $bin = $path; break; }
		}
	}
	return $bin;
}

//Gallery slug used by the shortcode: letters, numbers, _ . - only.
function gallery_name($var){
	$v = trim((string)$var);
	if(!preg_match('/^[A-Za-z0-9_.-]{1,'.GALLERY_MAX_NAME.'}$/', $v)){
		throw new Exception("Gallery name may only contain letters, numbers, and _.- (max ".GALLERY_MAX_NAME." characters).");
	}
	return $v;
}

//Web-root prefix, same rule ghoti.header.php uses for asset URLs, so uploaded
//(relative) image paths resolve correctly even when the app lives in a
//subdirectory.
function gallery_asset_base(){
	$base = '/';
	if(!empty($_SERVER['SCRIPT_NAME'])){
		$dir = str_replace('\\','/', dirname($_SERVER['SCRIPT_NAME']));
		$dir = rtrim($dir,'/');
		if($dir !== '' && $dir !== '.'){ $base = $dir.'/'; }
	}
	return $base;
}

//Turn a stored image reference into a usable src: remote/scheme URLs and
//root-absolute paths pass through; relative upload paths get the base prefix.
//Deliberately mirrors validate::url()'s allowed schemes (no data:/javascript:).
function gallery_image_src($url){
	$url = (string)$url;
	if($url === '' || preg_match('#^(https?:|mailto:)#i', $url) || $url[0] === '/'){
		return $url;
	}
	return gallery_asset_base().$url;
}

function gallery_valid_video_filename($filename){
	if(!is_string($filename) || $filename === '' || strlen($filename) > 255){ return false; }
	$ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
	return ($ext === 'ogv' || isset(GALLERY_VIDEO_MIME[$ext]))
		&& $filename[0] !== '.' && strpbrk($filename, "/\\") === false
		&& preg_match('/[\x00-\x1F\x7F]/u', $filename) === 0;
}

//Recognize only generated uploads and the reserved server-video path.
function gallery_video_filename($url){
	if(preg_match('#^files/gallery/[1-9][0-9]*/([a-f0-9]{32}\.(?:mp4|m4v|mov|qt|webm))$#D', $url, $matches)){
		return $matches[1];
	}
	if(strpos($url, GALLERY_VIDEO_DIR) !== 0){ return null; }
	$encoded = substr($url, strlen(GALLERY_VIDEO_DIR));
	$filename = rawurldecode($encoded);
	return rawurlencode($filename) === $encoded && gallery_valid_video_filename($filename) ? $filename : null;
}

//Remove locally uploaded media only when the stored path resolves directly
//inside its numbered upload directory.
function gallery_unlink_if_local($imageUrl){
	if(!is_string($imageUrl) || !preg_match('#^files/gallery/[0-9]+/[A-Za-z0-9._-]+$#', $imageUrl)){
		return;
	}
	$base = realpath(dirname(__DIR__, 2).'/files/gallery');
	$path = realpath(dirname(__DIR__, 2).'/'.$imageUrl);
	if($base !== false && $path === $base.'/'.substr($imageUrl, strlen('files/gallery/')) && is_file($path)){
		@unlink($path);
	}
}

/* Effective upload cap: our own constant clamped down to whatever PHP's
 * upload_max_filesize / post_max_size allow, so the error message is honest
 * ("error 1" from PHP's limit is confusing). */
function gallery_max_upload_bytes(){
	$limit = GALLERY_MAX_UPLOAD;
	foreach(array('upload_max_filesize','post_max_size') as $key){
		$value = trim((string)ini_get($key));
		if($value === ''){ continue; }
		$bytes = (int)$value;
		$unit = strtoupper(substr($value, -1));
		if($unit === 'G'){ $bytes *= 1073741824; }
		elseif($unit === 'M'){ $bytes *= 1048576; }
		elseif($unit === 'K'){ $bytes *= 1024; }
		if($bytes > 0 && $bytes < $limit){ $limit = $bytes; }
	}
	return $limit;
}

/* ---------------------------------------------------------------- *
 *  Public endpoint: standalone gallery page
 * ---------------------------------------------------------------- */

function getGalleryByName($name){
	try{
		$name = gallery_name($name);
	}catch (Exception $e){
		return "<p>Gallery not found.</p>";
	}
	$gallery = $_SESSION['galleryObj']->gallerydb->getGalleryByName($name);
	if(!$gallery){
		return "<p>Gallery not found.</p>";
	}
	return $_SESSION['galleryObj']->galleryui->renderGalleryPage($gallery);
}

function getGalleryById($id){
	try{
		$id = ghoti_validate()->id($id, "gallery id");
	}catch (Exception $e){
		return "<p>Gallery not found.</p>";
	}
	$gallery = $_SESSION['galleryObj']->gallerydb->getGalleryById($id);
	if(!$gallery){
		return "<p>Gallery not found.</p>";
	}
	return $_SESSION['galleryObj']->galleryui->renderGalleryPage($gallery);
}

/* ---------------------------------------------------------------- *
 *  Admin endpoints
 * ---------------------------------------------------------------- */

function getGalleryManager(){
	if(!ghoti_require_admin()){ return "<h1>Galleries</h1><p>Admin access required.</p>"; }
	$galleries = $_SESSION['galleryObj']->gallerydb->getAllGalleries();
	if(!is_array($galleries)){ $galleries = array(); }
	return $_SESSION['galleryObj']->galleryui->printManager($galleries);
}

function getGalleryEditor($id){
	if(!ghoti_require_admin()){ return "<h1>Edit Gallery</h1><p>Admin access required.</p>"; }
	try{
		$id = ghoti_validate()->id($id, "gallery id");
	}catch (Exception $e){
		return "<p>Invalid gallery.</p>";
	}
	$gallery = $_SESSION['galleryObj']->gallerydb->getGalleryById($id);
	if(!$gallery){ return "<p>Gallery not found.</p>"; }
	$photos = $_SESSION['galleryObj']->gallerydb->getPhotos($id);
	if(!is_array($photos)){ $photos = array(); }
	return $_SESSION['galleryObj']->galleryui->printEditor($gallery,$photos);
}

// Bind the opt-in to this gallery, not its editable slug. Older galleries default to off.
function gallery_members_enabled($gallery){
	$id = (int)$gallery['galleryId'];
	return isset(ghoti::$galleryUserUploads[$id], $gallery['createdAt'])
		&& ghoti::$galleryUserUploads[$id] === (int)$gallery['createdAt'];
}

function gallery_set_members($gallery, $enabled){
	if($enabled === null || gallery_members_enabled($gallery) === $enabled){ return true; }
	return ghoti::updateSettingsFile(static function($latest) use ($gallery, $enabled){
		$id = (int)$gallery['galleryId'];
		$grants = $latest['galleryUserUploads'] ?? array();
		if($enabled){ $grants[$id] = (int)$gallery['createdAt']; }
		else{ unset($grants[$id]); }
		$latest['galleryUserUploads'] = $grants;
		return $latest;
	});
}

function gallery_can_upload($gallery){
	$uid = ghoti_current_user_id();
	return $uid > 0 && (gallery_members_enabled($gallery) || (function_exists('isAdmin') && isAdmin($uid)));
}

function addGallery($name,$title,$description,$allowUserUploads = 0){
	if(!ghoti_require_admin()){ return "Admin access required."; }
	$v = ghoti_validate();
	try{
		$name        = gallery_name($name);
		$title       = $v->text($title, GALLERY_MAX_TITLE, true, "gallery title");
		$description = $v->text($description, GALLERY_MAX_DESC, false, "description");
	}catch (Exception $e){
		return $e->getMessage();
	}
	if($_SESSION['galleryObj']->gallerydb->nameInUse($name)){
		return "A gallery with that name already exists.";
	}
	ghoti::logInfo("gallery.async.php:addGallery", "Adding gallery '$name' from ".ghoti_remote_addr());
	$id = $_SESSION['galleryObj']->gallerydb->addGallery($name,$title,$description);
	if(!$id){ return "Could not create the gallery."; }
	if(in_array($allowUserUploads, array(true, 1, '1'), true)){
		$gallery = $_SESSION['galleryObj']->gallerydb->getGalleryById($id);
		if(!$gallery || gallery_set_members($gallery, true) !== true){
			return "Gallery created, but member uploads could not be enabled. Check site settings permissions.";
		}
	}
	return $id;
}

function editGallery($id,$name,$title,$description,$allowUserUploads = null){
	if(!ghoti_require_admin()){ return "Admin access required."; }
	$v = ghoti_validate();
	try{
		$id          = $v->id($id, "gallery id");
		$name        = gallery_name($name);
		$title       = $v->text($title, GALLERY_MAX_TITLE, true, "gallery title");
		$description = $v->text($description, GALLERY_MAX_DESC, false, "description");
	}catch (Exception $e){
		return $e->getMessage();
	}
	if($_SESSION['galleryObj']->gallerydb->nameInUse($name,$id)){
		return "A gallery with that name already exists.";
	}
	$db = $_SESSION['galleryObj']->gallerydb;
	$gallery = $db->getGalleryById($id);
	if(!$gallery){ return "Gallery not found."; }
	if(!$db->editGallery($id,$name,$title,$description)){ return "Could not save the gallery."; }
	$enabled = $allowUserUploads === null ? null : in_array($allowUserUploads, array(true, 1, '1'), true);
	return gallery_set_members($gallery, $enabled) === true
		? true : "Details saved, but the upload permission was not changed. Check site settings permissions.";
}

function deleteGallery($id){
	if(!ghoti_require_admin()){ return false; }
	try{
		$id = ghoti_validate()->id($id, "gallery id");
	}catch (Exception $e){
		return false;
	}
	$gallery = $_SESSION['galleryObj']->gallerydb->getGalleryById($id);
	if(!$gallery){ return false; }
	if(gallery_set_members($gallery, false) !== true){ return false; }
	$photos = $_SESSION['galleryObj']->gallerydb->getPhotos($id);
	if(is_array($photos)){
		foreach($photos as $photo){
			gallery_unlink_if_local($photo['imageUrl']);
		}
	}
	$_SESSION['galleryObj']->gallerydb->deleteGallery($id);
	ghoti::logInfo("gallery.async.php:deleteGallery", "Deleted gallery '".$gallery['name']."' (id $id) from ".ghoti_remote_addr());
	return true;
}

//Add a photo from a URL (scheme-checked like links/banners).
function addPhoto($galleryId,$imageUrl,$caption = ''){
	if(!ghoti_require_admin()){ return "Admin access required."; }
	$v = ghoti_validate();
	try{
		$galleryId = $v->id($galleryId, "gallery id");
		$imageUrl  = $v->url($imageUrl, true, "image URL");
		$caption   = $v->text($caption, GALLERY_MAX_CAPTION, false, "caption");
	}catch (Exception $e){
		return $e->getMessage();
	}
	//url() allows mailto: for links; an <img src> can't use it - reject here so
	//the stored value always matches what the renderer can actually emit.
	//(Control chars are stripped first - mirroring validate::url()'s probe - so
	//"mailto :x" / "mailto\x01:x" can't dodge the check.)
	if(preg_match('#^mailto:#i', preg_replace('/[\x00-\x20]+/', '', $imageUrl))){
		return "Image URLs must use http:// or https://.";
	}
	if(!$_SESSION['galleryObj']->gallerydb->getGalleryById($galleryId)){
		return "Gallery not found.";
	}
	return $_SESSION['galleryObj']->gallerydb->addPhoto($galleryId,$imageUrl,$caption)
		? true : "Could not add the photo.";
}

function addGalleryVideo($galleryId,$filename){
	if(!ghoti_require_admin()){ return "Admin access required."; }
	try{
		$galleryId = ghoti_validate()->id($galleryId, "gallery id");
	}catch (Exception $e){
		return $e->getMessage();
	}
	if(!gallery_valid_video_filename($filename)){
		return "Enter a filename ending in .mp4, .m4v, .mov, .qt, .webm, or .ogv.";
	}
	$galleryDb = $_SESSION['galleryObj']->gallerydb;
	if(!$galleryDb->getGalleryById($galleryId)){
		return "Gallery not found.";
	}
	$path = dirname(__DIR__, 2).'/'.GALLERY_VIDEO_DIR.$filename;
	if(is_link($path) || !is_file($path) || !is_readable($path)){
		return "The video file could not be read in ".GALLERY_VIDEO_DIR.".";
	}
	return $galleryDb->addPhoto($galleryId, GALLERY_VIDEO_DIR.rawurlencode($filename))
		? true : "Could not add the video.";
}

// Collect byte ranges only. Bound all walks together and never read opaque
// payloads or trust a handler string found in a comment, thumbnail or audio track.
function gallery_movie_atoms($fp, $range, &$budget){
	$atoms = array();
	if(!$range){ return $atoms; }
	list($pos, $end) = $range;
	while($pos < $end){
		if(--$budget < 0 || $end - $pos < 8 || fseek($fp, $pos) !== 0){ throw new UnexpectedValueException(); }
		$header = fread($fp, 8);
		if(strlen($header) !== 8){ throw new UnexpectedValueException(); }
		$size = unpack('N', $header)[1];
		$type = substr($header, 4);
		$offset = 8;
		if($size === 1){
			$extended = fread($fp, 8);
			// Uploads are below 4 GiB, so an extended size must have a zero high word.
			if(strlen($extended) !== 8 || unpack('N', $extended)[1] !== 0){ throw new UnexpectedValueException(); }
			$size = unpack('N', $extended, 4)[1];
			$offset = 16;
		}elseif($size === 0){ $size = $end - $pos; }
		if($size < $offset || $size > $end - $pos){ throw new UnexpectedValueException(); }
		$atoms[$type][] = array($pos + $offset, $pos + $size, $pos);
		$pos += $size;
	}
	return $atoms;
}

function gallery_movie_header($fp, $range, $length){
	if(!$range || $range[1] - $range[0] < $length || fseek($fp, $range[0]) !== 0){ return ''; }
	$bytes = fread($fp, $length);
	return strlen($bytes) === $length ? $bytes : '';
}

// Check the first visual sample description and locate real sample bytes without
// restricting the codec. This is container validation, not a playback guarantee.
function gallery_video_samples($fp, $table, $media, $fragmented){
	$desc = $table['stsd'][0] ?? null;
	$header = gallery_movie_header($fp, $desc, 44);
	if($header === ''){ return false; }
	$entry = unpack('Ncount/Nsize/x28/nwidth/nheight', $header, 4);
	if(!$entry['count'] || $entry['size'] < 86 || $entry['size'] > $desc[1] - $desc[0] - 8
		|| !$entry['width'] || !$entry['height']){ return false; }
	$sizes = $table['stsz'][0] ?? null;
	$header = gallery_movie_header($fp, $sizes, 12);
	if($header === ''){ return false; }
	list(, $bytes, $count) = unpack('N2', $header, 4);
	if(!$count){ return $fragmented; }
	if(!$bytes){
		if($count * 4 > $sizes[1] - $sizes[0] - 12){ return false; }
		$bytes = unpack('N', gallery_movie_header($fp, $sizes, 16), 12)[1];
	}
	$wide = isset($table['co64']);
	$chunks = $table['co64'][0] ?? $table['stco'][0] ?? null;
	$header = gallery_movie_header($fp, $chunks, $wide ? 16 : 12);
	if($header === '' || !$bytes){ return false; }
	$total = unpack('N', $header, 4)[1];
	if(!$total || $total * ($wide ? 8 : 4) > $chunks[1] - $chunks[0] - 8){ return false; }
	$offset = unpack($wide ? 'J' : 'N', $header, 8)[1];
	foreach($media as list($start, $end)){
		if($offset >= $start && $offset <= $end - $bytes){ return true; }
	}
	return false;
}

// Resolve contiguous runs using trun sizes, then tfhd and trex defaults.
function gallery_fragment_runs($fp, $track, $defaults, $media, $moof, &$cursor){
	$range = $track['tfhd'][0] ?? null;
	$length = $range ? $range[1] - $range[0] : 0;
	if($length < 8 || $length > 32){ throw new UnexpectedValueException(); }
	$header = gallery_movie_header($fp, $range, $length);
	$flags = unpack('N', $header)[1];
	$id = substr($header, 4, 4);
	$pos = 8 + (($flags & 1) ? 8 : 0) + (($flags & 2) ? 4 : 0) + (($flags & 8) ? 4 : 0);
	if(($flags & ~0x02003b) || $length !== $pos + (($flags & 16) ? 4 : 0) + (($flags & 32) ? 4 : 0)){
		throw new UnexpectedValueException();
	}
	$base = ($flags & 1) ? unpack('J', $header, 8)[1] : (($flags & 0x020000) ? $moof : $cursor);
	if($base < 0 || $base > 0xffffffff){ throw new UnexpectedValueException(); }
	$default = ($flags & 16) ? unpack('N', $header, $pos)[1] : ($defaults[$id] ?? 0);
	$cursor = $base;
	if(empty($track['trun'])){ throw new UnexpectedValueException(); }
	foreach($track['trun'] as $range){
		$length = $range[1] - $range[0];
		if($length < 8 || $length > 4194304){ throw new UnexpectedValueException(); }
		$run = gallery_movie_header($fp, $range, $length);
		list(, $flags, $count) = unpack('N2', $run);
		$pos = 8 + (($flags & 1) ? 4 : 0) + (($flags & 4) ? 4 : 0);
		$stride = 4 * substr_count(decbin(($flags >> 8) & 15), '1');
		if(!$count || ($flags & ~0x01000f05) || $length !== $pos + $stride * $count){ throw new UnexpectedValueException(); }
		if($flags & 1){
			$delta = unpack('N', $run, 8)[1];
			$cursor = $base + ($delta >= 0x80000000 ? $delta - 0x100000000 : $delta);
		}
		$bytes = $default * $count;
		if($flags & 0x200){
			$bytes = 0;
			for($pos += ($flags & 0x100) ? 4 : 0; $pos < $length; $pos += $stride){
				$size = unpack('N', $run, $pos)[1];
				if(!$size){ throw new UnexpectedValueException(); }
				$bytes += $size;
			}
		}
		foreach($media as list($start, $end)){
			if($bytes && $cursor >= $start && $cursor <= $end - $bytes){ $cursor += $bytes; continue 2; }
		}
		throw new UnexpectedValueException();
	}
	return $id;
}

function gallery_movie_has_video($fp, $length){
	$budget = 4096;
	$root = gallery_movie_atoms($fp, array(0, $length), $budget);
	if(empty($root['mdat'])){ return false; }
	foreach($root['mdat'] as list($start, $end)){ if($end <= $start){ return false; } }
	$movie = gallery_movie_atoms($fp, $root['moov'][0] ?? null, $budget);
	// In fragmented movies the sample counts live in track runs, not stsz.
	$runs = array();
	$defaults = array();
	$extensions = gallery_movie_atoms($fp, $movie['mvex'][0] ?? null, $budget);
	foreach($extensions['trex'] ?? array() as $range){
		$header = gallery_movie_header($fp, $range, 24);
		if($header === ''){ return false; }
		$defaults[substr($header, 4, 4)] = unpack('N', $header, 16)[1];
	}
	foreach($root['moof'] ?? array() as $fragment){
		$cursor = $fragment[2];
		$parts = gallery_movie_atoms($fp, $fragment, $budget);
		foreach($parts['traf'] ?? array() as $part){
			$run = gallery_movie_atoms($fp, $part, $budget);
			$id = gallery_fragment_runs($fp, $run, $defaults, $root['mdat'], $fragment[2], $cursor);
			$runs[$id] = true;
		}
	}
	foreach($movie['trak'] ?? array() as $track){
		$parts = gallery_movie_atoms($fp, $track, $budget);
		$media = gallery_movie_atoms($fp, $parts['mdia'][0] ?? null, $budget);
		$handler = gallery_movie_header($fp, $media['hdlr'][0] ?? null, 12);
		if(substr($handler, 8) !== 'vide'){ continue; }
		$info = gallery_movie_atoms($fp, $media['minf'][0] ?? null, $budget);
		$table = gallery_movie_atoms($fp, $info['stbl'][0] ?? null, $budget);
		$header = gallery_movie_header($fp, $parts['tkhd'][0] ?? null, 24);
		$id = $header === '' ? '' : substr($header, ord($header[0]) === 1 ? 20 : 12, 4);
		if(gallery_video_samples($fp, $table, $root['mdat'], isset($runs[$id]))){ return true; }
	}
	return false;
}

// EBML identifiers retain their width bit; sizes and block track numbers do not.
function gallery_webm_vint($head, &$pos, $end, $identifier = false){
	if($pos >= $end || !isset($head[$pos])){ throw new UnexpectedValueException(); }
	$first = ord($head[$pos++]);
	$mask = 128;
	for($width = 1; $mask && !($first & $mask); $width++){ $mask >>= 1; }
	if(!$mask || ($identifier && $width > 4) || $pos + $width - 1 > min($end, strlen($head))){
		throw new UnexpectedValueException();
	}
	$value = $identifier ? $first : $first ^ $mask;
	for($i = 1; $i < $width; $i++){ $value = ($value << 8) | ord($head[$pos++]); }
	return !$identifier && $value === (1 << (7 * $width)) - 1 ? null : $value;
}

function gallery_webm_elements($head, $pos, $end){
	while($pos < $end){
		$id = gallery_webm_vint($head, $pos, $end, true);
		$size = gallery_webm_vint($head, $pos, $end);
		// Streaming segments and clusters may omit a finite size, never blocks.
		if($size === null && in_array($id, array(0x18538067, 0x1f43b675), true)){ $size = $end - $pos; }
		if($size === null || $size > $end - $pos){ throw new UnexpectedValueException(); }
		yield array($id, $pos, $pos + $size);
		$pos += $size;
	}
}

function gallery_webm_has_video($head, $length){
	$tracks = array();
	foreach(gallery_webm_elements($head, 0, $length) as list($id, $start, $end)){
		if($id !== 0x18538067){ continue; } // Segment
		foreach(gallery_webm_elements($head, $start, $end) as list($type, $from, $to)){
			if($type === 0x1654ae6b){ // Tracks
				foreach(gallery_webm_elements($head, $from, $to) as list($entry, $a, $b)){
					if($entry !== 0xae){ continue; }
					$fields = array();
					foreach(gallery_webm_elements($head, $a, $b) as list($key, $i, $j)){
						if($j <= strlen($head) && $j - $i <= 8){ $fields[$key] = substr($head, $i, $j - $i); }
					}
					$number = hexdec(bin2hex($fields[0xd7] ?? ''));
					if($number && ($fields[0x83] ?? '') === "\x01" && in_array($fields[0x86] ?? '', array('V_VP8', 'V_VP9', 'V_AV1'), true)){
						$tracks[$number] = true;
					}
				}
			}elseif($type === 0x1f43b675){ // Cluster
				foreach(gallery_webm_elements($head, $from, $to) as list($kind, $a, $b)){
					if($kind !== 0xa3 && $kind !== 0xa0){ continue; }
					$blocks = $kind === 0xa0 ? gallery_webm_elements($head, $a, $b) : array(array(0xa1, $a, $b));
					foreach($blocks as list($key, $pos, $limit)){
						if($key !== 0xa1){ continue; }
						$track = gallery_webm_vint($head, $pos, $limit);
						// Require timestamp, flags and a nonempty, unlaced frame.
						if(isset($tracks[$track], $head[$pos+2]) && $limit > $pos + 3 && !(ord($head[$pos+2]) & 6)){ return true; }
					}
				}
			}
		}
		return false;
	}
	return false;
}

// Inspect bounded container metadata as well as libmagic; no transcoder runs on member files.
function gallery_valid_video_upload($path, $ext, $mime){
	if(!isset(GALLERY_VIDEO_MIME[$ext]) || !in_array($mime, GALLERY_VIDEO_MIME[$ext], true)){ return false; }
	$fp = fopen($path, 'rb');
	if(!$fp){ return false; }
	try{
		if($ext === 'webm'){
			$head = fread($fp, 65536);
			return $head !== false && str_starts_with($head, "\x1A\x45\xDF\xA3")
				&& str_contains(substr($head, 0, 256), "\x42\x82\x84webm")
				&& gallery_webm_has_video($head, filesize($path));
		}
		// Older QuickTime files can lack a file-type atom.
		if($mime !== 'video/quicktime' && substr(fread($fp, 8), 4) !== 'ftyp'){ return false; }
		return gallery_movie_has_video($fp, filesize($path));
	}catch(UnexpectedValueException $e){
		return false;
	}finally{ fclose($fp); }
}

function gallery_image_size_allowed($width, $height){
	return $width > 0 && $height > 0 && $width * $height <= 50000000;
}

// Re-encode member and camera photos privately. Restrict the input coder, resource usage and
// output size, keep orientation, and remove embedded location and camera data.
function gallery_publish_image($src, $dest, $ext, $limit){
	$bin = gallery_convert_bin();
	if(!$bin || !function_exists('proc_open')){ return false; }
	$camera = isset(GALLERY_CAMERA_MIME[$ext]);
	$format = array('jpg'=>'jpeg', 'heif'=>'heic', 'tif'=>'tiff')[$ext] ?? $ext;
	$input = $format.':'.$src.($camera ? '[0]' : '');
	$output = $camera ? 'jpeg' : $format;
	$tmp = tempnam(sys_get_temp_dir(), 'gallery-');
	if(!$tmp){ return false; }
	try{
		$cmd = array('timeout', '20', $bin, '-limit','thread','2', '-limit','memory','128MiB',
			'-limit','map','256MiB', '-limit','disk','256MiB', '-limit','list-length','200',
			'-limit','width','16384', '-limit','height','16384');
		$io = array(0=>array('file','/dev/null','r'), 1=>array('file','/dev/null','w'), 2=>array('file','/dev/null','w'));
		if($camera){
			// PHP cannot reliably read HEIF dimensions. Ask the same restricted
			// decoder for the primary image size before starting conversion.
			$ping = array_merge($cmd, array('-ping', $input, '-format', '%w %h', 'info:'));
			$proc = @proc_open($ping, array(1=>array('pipe','w')) + $io, $pipes);
			if(!is_resource($proc)){ return false; }
			$size = stream_get_contents($pipes[1], 32);
			fclose($pipes[1]);
			if(proc_close($proc) !== 0 || !preg_match('/^([0-9]{1,5}) ([0-9]{1,5})$/D', $size, $parts)
				|| !gallery_image_size_allowed((int)$parts[1], (int)$parts[2])){ return false; }
		}
		$cmd = array_merge($cmd, array($input, '-auto-orient', '-strip', '-quality', $camera ? '85' : '90', $output.':'.$tmp));
		$proc = @proc_open($cmd, $io, $pipes);
		if(!is_resource($proc) || proc_close($proc) !== 0){ return false; }
		clearstatcache(true, $tmp);
		if(filesize($tmp) < 1 || filesize($tmp) > $limit){ return false; }
		if($camera){
			$info = @getimagesize($tmp);
			if(!$info || $info['mime'] !== 'image/jpeg' || !gallery_image_size_allowed($info[0], $info[1])){ return false; }
		}
		return @rename($tmp, $dest);
	}finally{ if(is_file($tmp)){ @unlink($tmp); } }
}

// The existing CSRF-protected multipart endpoint accepts one file per request.
function uploadPhoto($galleryId){
	if(!ghoti_require_login()){ return "Sign in to upload."; }
	try{
		$galleryId = ghoti_validate()->id($galleryId, "gallery id");
	}catch (Exception $e){
		return $e->getMessage();
	}
	ghoti::logDebug("gallery.async.php:uploadPhoto", "start galleryId=$galleryId by uid ".ghoti_current_user_id());
	$gallery = $_SESSION['galleryObj']->gallerydb->getGalleryById($galleryId);
	if(!$gallery || !gallery_can_upload($gallery)){ return "Uploads are not enabled for this gallery."; }
	$admin = function_exists('isAdmin') && isAdmin(ghoti_current_user_id());
	if(!$admin){
		if(!function_exists('login_throttle_store')){ return 'Upload service unavailable.'; }
		$throttle = login_throttle_store();
		$key = 'gallery-upload:'.ghoti_current_user_id();
		if(!$throttle->takeSlot($key, 30, 3600)){ return "Upload limit reached. Try again later."; }
	}
	if(!isset($_FILES['file'])){
		return "No file was uploaded.";
	}
	$file = $_FILES['file'];
	if(!isset($file['error']) || $file['error'] !== UPLOAD_ERR_OK){
		$code = isset($file['error']) ? (int)$file['error'] : -1;
		ghoti::logWarn("gallery.async.php:uploadPhoto", "PHP upload error $code for galleryId=$galleryId by uid ".ghoti_current_user_id());
		return "Upload failed (error $code).";
	}
	if(!is_uploaded_file($file['tmp_name'])){
		ghoti::logError("gallery.async.php:uploadPhoto", "is_uploaded_file() check failed (possible tampering) for galleryId=$galleryId by uid ".ghoti_current_user_id());
		return "Upload failed.";
	}
	$maxUpload = gallery_max_upload_bytes();
	if((int)$file['size'] > $maxUpload){
		$human = $maxUpload >= 1048576
			? floor($maxUpload/1048576)."MB"
			: max(1, floor($maxUpload/1024))."KB";
		ghoti::logWarn("gallery.async.php:uploadPhoto", "rejected oversize upload (".$file['size']." bytes > $maxUpload) for galleryId=$galleryId by uid ".ghoti_current_user_id());
		return "File is too large (max ".$human.").";
	}
	$ext = strtolower(pathinfo((string)$file['name'], PATHINFO_EXTENSION));
	$images = array('jpg'=>'image/jpeg', 'jpeg'=>'image/jpeg', 'png'=>'image/png',
		'gif'=>'image/gif', 'webp'=>'image/webp', 'avif'=>'image/avif');
	$isVideo = isset(GALLERY_VIDEO_MIME[$ext]);
	$convert = isset(GALLERY_CAMERA_MIME[$ext]) && ($admin || in_array($ext, array('heic','heif'), true));
	if(!$isVideo && !isset($images[$ext]) && !$convert){ return "Unsupported photo or video format."; }
	if(!class_exists('finfo')){ return "Upload validation is unavailable."; }
	$mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
	if($isVideo){
		if(!gallery_valid_video_upload($file['tmp_name'], $ext, $mime)){ return "Invalid video or mismatched file extension."; }
	}elseif($convert){
		if(!in_array($mime, GALLERY_CAMERA_MIME[$ext], true)){ return "Invalid camera image."; }
	}else{
		$info = @getimagesize($file['tmp_name']);
		if(!$info || $mime !== $images[$ext] || $info['mime'] !== $mime || $info[0] < 1 || $info[1] < 1){
			return "Invalid image or mismatched file extension.";
		}
	}
	$dir = dirname(__DIR__, 2).'/files/gallery/'.$galleryId;
	if(is_link($dir) || is_link(dirname($dir)) || is_link(dirname($dir, 2))){ return "Invalid upload directory."; }
	if(!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)){
		ghoti::logError("gallery.async.php:uploadPhoto", "could not create upload directory '$dir'");
		return "Could not create the upload directory.";
	}
	if(!is_dir($dir) || !is_writable($dir)){
		ghoti::logError("gallery.async.php:uploadPhoto", "upload directory '$dir' not writable");
		return "The upload directory is not writable.";
	}
	$newName = bin2hex(random_bytes(16)).'.'.($convert ? 'jpg' : $ext);
	$dest = $dir.'/'.$newName;
	if($convert || (!$admin && !$isVideo)){
		if((!$convert && !gallery_image_size_allowed($info[0], $info[1])) || !gallery_publish_image($file['tmp_name'], $dest, $ext, $maxUpload)){
			ghoti::logWarn("gallery.async.php:uploadPhoto", "Image processing failed for gallery $galleryId");
			return "Could not process this image. Try a smaller photo or contact the administrator.";
		}
	}elseif(!move_uploaded_file($file['tmp_name'], $dest)){
		ghoti::logError("gallery.async.php:uploadPhoto", "move_uploaded_file() failed for galleryId=$galleryId by uid ".ghoti_current_user_id());
		return "Could not save the uploaded file.";
	}
	@chmod($dest, 0644);
	$imageUrl = 'files/gallery/'.$galleryId.'/'.$newName;
	try{
		$added = $_SESSION['galleryObj']->gallerydb->addPhoto($galleryId, $imageUrl, '');
	}catch(Throwable $e){
		@unlink($dest);
		throw $e;
	}
	if(!$added){
		@unlink($dest); // don't leave an orphan on disk the client was told about
		ghoti::logError("gallery.async.php:uploadPhoto", "addPhoto() failed after saving file, removed orphan '$dest'");
		return "The file was uploaded but could not be added to the gallery - please try again.";
	}
	ghoti::logInfo("gallery.async.php:uploadPhoto", "uploaded '$imageUrl' by uid ".ghoti_current_user_id());
	return $imageUrl;
}

function bulkGalleryPhotos($galleryId, $action, $ids){
	if(!ghoti_require_admin() || !is_int($galleryId) || $galleryId < 1
		|| !in_array($action, array('up','down','top','bottom','delete'), true)
		|| !is_array($ids) || !array_is_list($ids) || !$ids){ return false; }
	$selected = array();
	foreach($ids as $id){
		if(!is_int($id) || $id < 1 || isset($selected[$id])){ return false; }
		$selected[$id] = true;
	}
	$result = $_SESSION['galleryObj']->gallerydb->bulkPhotos($galleryId, $action, $selected);
	if(!$result){ return false; }
	foreach($result['removed'] as $url){
		if(str_starts_with($url, 'files/gallery/'.$galleryId.'/')){ gallery_unlink_if_local($url); }
	}
	return $result['order'];
}

function deletePhoto($photoId){
	if(!ghoti_require_admin()){ return false; }
	try{
		$photoId = ghoti_validate()->id($photoId, "photo id");
	}catch (Exception $e){
		return false;
	}
	$result = $_SESSION['galleryObj']->gallerydb->deletePhoto($photoId);
	if(is_array($result)){
		gallery_unlink_if_local($result['imageUrl']);
		return true;
	}
	return false;
}

function setPhotoCaption($photoId,$caption){
	if(!ghoti_require_admin()){ return false; }
	try{
		$photoId = ghoti_validate()->id($photoId, "photo id");
		$caption = ghoti_validate()->text($caption, GALLERY_MAX_CAPTION, false, "caption");
	}catch (Exception $e){
		return $e->getMessage();
	}
	return $_SESSION['galleryObj']->gallerydb->setPhotoCaption($photoId,$caption);
}

function movePhoto($photoId,$direction){
	if(!ghoti_require_admin()){ return false; }
	try{
		$photoId = ghoti_validate()->id($photoId, "photo id");
	}catch (Exception $e){
		return false;
	}
	$direction = ((int)$direction < 0) ? -1 : 1;
	return $_SESSION['galleryObj']->gallerydb->movePhoto($photoId,$direction);
}

ghoti_async_register(
	"getGalleryByName",
	"getGalleryById",
	"getGalleryManager",
	"getGalleryEditor",
	"addGallery",
	"editGallery",
	"deleteGallery",
	"addPhoto",
	"addGalleryVideo",
	"uploadPhoto",
	"bulkGalleryPhotos",
	"deletePhoto",
	"setPhotoCaption",
	"movePhoto"
);

/* ---------------------------------------------------------------- *
 *  Shortcode: [gallery:NAME] / [gallery NAME] inside page content.
 *  Registered with the core shortcode system (ghoti.async.php); expansion
 *  happens in getPage() so every public page view picks it up.
 * ---------------------------------------------------------------- */

function gallery_shortcode_expand($matches){
	$name = isset($matches[1]) ? trim($matches[1]) : '';
	if($name === '' || !isset($_SESSION['galleryObj'])){ return ''; }
	$gallery = $_SESSION['galleryObj']->gallerydb->getGalleryByName($name);
	if(!$gallery){
		return '<p class="ghotiGalleryMissing">Gallery "'.htmlspecialchars($name, ENT_QUOTES).'" not found.</p>';
	}
	return $_SESSION['galleryObj']->galleryui->renderGalleryInline($gallery);
}
ghoti_register_shortcode('gallery', 'gallery_shortcode_expand');

/* ---------------------------------------------------------------- *
 *  UI renderer (class galleryui)
 * ---------------------------------------------------------------- */

class galleryui{
	public $output;

	//Standalone page: hero header + grid + lightbox wiring data.
	public function renderGalleryPage($gallery){
		$photos = $_SESSION['galleryObj']->gallerydb->getPhotos($gallery['galleryId']);
		if(!is_array($photos)){ $photos = array(); }
		$esc = function($value){ return htmlspecialchars((string)$value, ENT_QUOTES); };
		$o  = "<div class=\"ghotiGalleryPage\" data-gallery=\"".$esc($gallery['name'])."\">\n";
		$o .= "<header class=\"ghotiGalleryHero\">\n";
		$o .= "<h1 class=\"ghotiGalleryTitle\">".$esc($gallery['title'])."</h1>\n";
		if($gallery['description'] !== ''){
			$o .= "<p class=\"ghotiGalleryBlurb\">".$esc($gallery['description'])."</p>\n";
		}
		$o .= "<span class=\"ghotiGalleryCount\">".count($photos)." item".(count($photos) === 1 ? '' : 's')."</span>\n";
		$o .= "</header>\n";
		if(gallery_can_upload($gallery)){ $o .= $this->uploadControl($gallery); }
		$o .= $this->renderGrid($gallery, $photos, $esc);
		$o .= "</div>\n";
		return $o;
	}

	//Inline embed used by the shortcode: compact header + grid. The lightbox
	//is global (gallery.js listens for clicks anywhere), so no extra JS needed.
	public function renderGalleryInline($gallery){
		$photos = $_SESSION['galleryObj']->gallerydb->getPhotos($gallery['galleryId']);
		if(!is_array($photos)){ $photos = array(); }
		$esc = function($value){ return htmlspecialchars((string)$value, ENT_QUOTES); };
		$o  = "<div class=\"ghotiGallery ghotiGalleryInline\" data-gallery=\"".$esc($gallery['name'])."\">\n";
		$o .= "<h2 class=\"ghotiGalleryTitle\">".$esc($gallery['title'])."</h2>\n";
		if($gallery['description'] !== ''){
			$o .= "<p class=\"ghotiGalleryBlurb\">".$esc($gallery['description'])."</p>\n";
		}
		if(gallery_can_upload($gallery)){ $o .= $this->uploadControl($gallery); }
		$o .= $this->renderGrid($gallery, $photos, $esc);
		$o .= "</div>\n";
		return $o;
	}

	private function uploadControl($gallery, $editor = false){
		$limit = round(gallery_max_upload_bytes() / 1048576, 2);
		$types = 'JPG, PNG, GIF, WebP, AVIF, HEIC, HEIF'.($editor ? ', TIFF, BMP' : '').'; MOV, QT, M4V, MP4, WebM';
		$accept = '.jpg,.jpeg,.png,.gif,.webp,.avif,.heic,.heif,image/heic,image/heif'
			.',.mov,.qt,.m4v,.mp4,.webm,video/quicktime,video/x-m4v,video/mp4,video/webm';
		if($editor){ $accept .= ',.tif,.tiff,.bmp'; }
		return '<div class="ghotiGalleryUpload" data-upload-gallery="'.(int)$gallery['galleryId'].'">'
			.'<label class="ghotiGalleryUploadZone"><b>Upload photos or videos</b>'
			.'<span>Drop files here or choose files &middot; '.$types.' &middot; '.$limit.' MB per file</span>'
			.'<span>Uploads are public. HEIC/HEIF photos become JPEGs. Videos keep their original metadata and may require downloading.</span>'
			.'<input type="file" multiple accept="'.$accept.'" /></label>'
			.'<p class="ghotiHelpText" role="status" aria-live="polite"></p></div>';
	}

	private function renderGrid($gallery, $photos, $esc){
		if(empty($photos)){
			return "<div class=\"ghotiGalleryEmpty\">This gallery has no photos or videos yet.</div>\n";
		}
		$o  = "<div class=\"ghotiGalleryGrid\">\n";
		$index = 0;
		foreach($photos as $photo){
			$filename = gallery_video_filename($photo['imageUrl']);
			if($filename !== null){
				$src = $esc(gallery_asset_base().$photo['imageUrl']);
				$label = $photo['caption'] !== '' ? $photo['caption'] : (str_starts_with($photo['imageUrl'], GALLERY_VIDEO_DIR) ? $filename : $gallery['title'].' video');
				$o .= "<figure class=\"ghotiGalleryVideo\">\n";
				$o .= "<video controls playsinline preload=\"none\" src=\"".$src."\" aria-label=\"".$esc($label)."\"></video>\n";
				$o .= "<figcaption><span>".$esc($label)."</span> "
					."<a href=\"".$src."?download=1\" download=\"".$esc($filename)."\" aria-label=\"Download video &ndash; " .$esc($label)."\">Download video</a></figcaption>\n";
				$o .= "</figure>\n";
				continue;
			}
			$index++;
			$src = gallery_image_src($photo['imageUrl']);
			$cap = ($photo['caption'] !== '') ? $photo['caption'] : $gallery['title'];
			$o .= "<figure class=\"ghotiGalleryItem\" data-photo-id=\"".(int)$photo['photoId']."\" style=\"--i:".$index."\">\n";
			$o .= "<img src=\"".$esc($src)."\" alt=\"".$esc($cap)."\" loading=\"lazy\" />\n";
			if($photo['caption'] !== ''){
				$o .= "<figcaption>".$esc($photo['caption'])."</figcaption>\n";
			}
			$o .= "</figure>\n";
		}
		$o .= "</div>\n";
		return $o;
	}

	//Admin: gallery list + "new gallery" entry point.
	public function printManager($galleries){
		$esc = function($value){ return htmlspecialchars((string)$value, ENT_QUOTES); };
		$o  = "<section id=\"ghotiGalleryManager\" class=\"ghotiAdminPanel\">\n";
		$o .= "<div class=\"ghotiCrudHeader\"><div><h1>Galleries</h1><p class=\"ghotiHelpText\">Photo and video galleries you can also embed in another page.</p></div>";
		$o .= "<button type=\"button\" class=\"ghotiButton\" onclick=\"galleryNewForm();\">New Gallery</button></div>\n";
		$docs = ghoti_docs_panel("How to use galleries", "embed, add photos and videos, manage", array(
			array('heading' => 'Display a gallery',
				'list' => array('<b>Standalone page</b> &mdash; press <i>View</i> on a gallery card (or link to it from anywhere). It renders as its own page with a title and the full gallery.',
					'<b>Embedded in another page</b> &mdash; edit any page and put the gallery&rsquo;s embed code in the body: <code class="ghotiDocCode">[gallery:NAME]</code>',
					'The gallery renders in place of that code whenever the page is viewed. Use the same code on as many pages as you like &mdash; change the gallery once and every page using it updates automatically.')),
			array('heading' => 'Member uploads',
				'list' => array('Enable <b>Allow signed-in users to upload photos and videos</b> for each gallery that accepts contributions. It is off by default.',
					'Photos and videos appear immediately on the gallery page and all embeds. Signed-in members can upload but cannot manage items. Each member gets 30 upload attempts per hour.')),
			array('heading' => 'Add photos and videos',
				'list' => array('<b>Image URL</b> &mdash; paste a direct link to an image file (http:// or https://).',
					'<b>Upload</b> &mdash; drag and drop files onto the upload zone, or click it to browse. Upload JPG, PNG, GIF, WebP, AVIF, HEIC or HEIF photos and MOV, QT, M4V, MP4 or WebM videos. HEIC and HEIF photos become JPEGs, as do TIFF and BMP files in the admin editor. Videos are not transcoded. File size is limited by the server.')),
			array('heading' => 'Add server videos',
				'list' => array('Copy the video into <code>files/gallery/videos/</code> on the server. Open the gallery editor, enter its exact filename under <b>Server video filename</b>, and select <b>Add video</b>.',
					'Use MP4 with H.264 video and AAC audio for broad browser support. MOV, QT, M4V, WebM and Ogg video (.ogv) can also be linked. The web server delivers these public files directly, bypassing PHP upload limits.')),
			array('heading' => 'Manage gallery items',
				'list' => array('<b>Caption</b> &mdash; type into the caption box; it saves as soon as you leave the field.',
					'<b>Bulk actions</b> &mdash; check entries or select all. Move each group one place up or down, move the selection to the top or bottom in gallery order, or confirm Delete selected.',
					'<b>Order</b> &mdash; use the up/down arrows to reorder photos and videos.',
					'<b>Delete</b> &mdash; removes the gallery entry and deletes uploaded photos and videos from disk. Removing a server video keeps the original file.')),
			array('heading' => 'Viewing on the site',
				'list' => array('Visitors can play videos directly in the gallery or select <b>Download video</b>.',
					'Click a photo to open the lightbox. Use the arrow keys to browse photos and Esc to close it.'))
		));
		$o .= "<div class=\"ghotiGalleryManagerList\">\n";
		if(empty($galleries)){
			$o .= "<p class=\"ghotiEmptyState\">No galleries yet. Create your first one.</p>\n";
		}
		foreach($galleries as $g){
			$id = (int)$g['galleryId'];
			$o .= "<article class=\"ghotiGalleryCard\">\n";
			$o .= "<div class=\"ghotiGalleryCardBody\">\n";
			$o .= "<h2>".$esc($g['title'])."</h2>\n";
			$o .= "<p class=\"ghotiCrudMeta\"><code>[gallery:".$esc($g['name'])."]</code> &middot; ".$g['photoCount']." item".($g['photoCount'] === 1 ? '' : 's')."</p>\n";
			if($g['description'] !== ''){
				$o .= "<p class=\"ghotiGalleryCardDesc\">".$esc($g['description'])."</p>\n";
			}
			$o .= "</div>\n";
			$o .= "<div class=\"ghotiCrudActions\">\n";
			$o .= "<button type=\"button\" class=\"ghotiButton ghotiButtonCompact ghotiButtonSecondary\" onclick=\"galleryView(".(int)$id.");\">View</button>";
			$o .= "<button type=\"button\" class=\"ghotiButton ghotiButtonCompact\" onclick=\"galleryEditor(".(int)$id.");\">Edit</button>";
			$o .= "<button type=\"button\" class=\"ghotiButton ghotiButtonCompact ghotiButtonDanger\" onclick=\"galleryDelete(".(int)$id.");\">Delete</button>";
			$o .= "</div>\n";
			$o .= "</article>\n";
		}
		$o .= "</div>\n";
		$o .= $docs;
		$o .= "</section>\n";
		return $o;
	}

	//Admin: edit one gallery - fields up top, photos below, add/upload controls.
	public function printEditor($gallery,$photos){
		$esc = function($value){ return htmlspecialchars((string)$value, ENT_QUOTES); };
		$id = (int)$gallery['galleryId'];
		$o  = "<section id=\"ghotiGalleryEditor\" class=\"ghotiAdminPanel\">\n";
		$o .= "<div class=\"ghotiCrudHeader\"><div><h1>Edit Gallery</h1><p class=\"ghotiHelpText\">Embed this gallery anywhere with <code>[gallery:".$esc($gallery['name'])."]</code>.</p></div>";
		$o .= "<button type=\"button\" class=\"ghotiButton ghotiButtonSecondary\" onclick=\"galleryManager();\">&larr; All galleries</button></div>\n";

		$o .= "<form id=\"galleryEditForm\" class=\"ghotiForm\" action=\"#\" onsubmit=\"gallerySaveDetails(); return false;\">\n";
		$o .= "<div class=\"ghotiFormGrid\">\n";
		$o .= "<label class=\"ghotiField\"><span>Name (slug)</span><input type=\"text\" id=\"galleryName\" maxlength=\"80\" value=\"".$esc($gallery['name'])."\" autocomplete=\"off\" /></label>\n";
		$o .= "<label class=\"ghotiField\"><span>Title</span><input type=\"text\" id=\"galleryTitle\" maxlength=\"120\" value=\"".$esc($gallery['title'])."\" /></label>\n";
		$o .= "<label class=\"ghotiField ghotiFieldWide\"><span>Description</span><input type=\"text\" id=\"galleryDescription\" maxlength=\"500\" value=\"".$esc($gallery['description'])."\" /></label>\n";
		$o .= '<label class="ghotiFieldWide"><input type="checkbox" id="galleryAllowUserUploads"'
			.(gallery_members_enabled($gallery) ? ' checked' : '').' /> Allow signed-in users to upload photos and videos</label>'
			.'<p class="ghotiHelpText ghotiFieldWide">Uploads are public immediately. Only admins can manage them.</p>';
		$o .= "</div>\n";
		$o .= "<div class=\"ghotiFormActions\"><button type=\"submit\" class=\"ghotiButton\">Save details</button></div>\n";
		$o .= "</form>\n";

		$o .= "<div class=\"ghotiGalleryAdd\">\n";
		$o .= "<div class=\"ghotiCrudHeader\"><h2>Add photos and videos</h2></div>\n";
		$o .= "<form id=\"galleryAddUrlForm\" class=\"ghotiForm ghotiInlineForm\" action=\"#\" onsubmit=\"galleryAddPhotoUrl(".$id."); return false;\">\n";
		$o .= "<label class=\"ghotiField\"><span>Image URL</span><input type=\"text\" id=\"galleryPhotoUrl\" size=\"40\" placeholder=\"https://example.com/photo.jpg\" /></label>\n";
		$o .= "<div class=\"ghotiFormActions\"><button type=\"submit\" class=\"ghotiButton\">Add from URL</button></div>\n";
		$o .= "</form>\n";
		$o .= $this->uploadControl($gallery, true);
		$o .= "</div>\n";
		$o .= "<div class=\"ghotiGalleryAdd\">\n";
		$o .= "<div class=\"ghotiCrudHeader\"><h2>Add a server video</h2></div>\n";
		$o .= "<p class=\"ghotiHelpText\" id=\"galleryVideoHelp\">Copy an MP4, MOV, QT, M4V, WebM or Ogg video (.ogv) into <code>".GALLERY_VIDEO_DIR."</code> on the server, then enter its exact filename below.</p>\n";
		$o .= "<form class=\"ghotiForm ghotiInlineForm\" action=\"#\" onsubmit=\"galleryAddServerVideo(".$id."); return false;\">\n";
		$o .= "<label class=\"ghotiField\"><span>Server video filename</span><input type=\"text\" id=\"galleryVideoFilename\" maxlength=\"255\" placeholder=\"Summer trip.mp4\" aria-describedby=\"galleryVideoHelp\" required /></label>\n";
		$o .= "<div class=\"ghotiFormActions\"><button type=\"submit\" class=\"ghotiButton\">Add video</button></div>\n";
		$o .= "</form>\n";
		$o .= "</div>\n";

		$o .= "<div id=\"galleryPhotoList\" class=\"ghotiGalleryPhotoList\">\n";
		if(empty($photos)){
			$o .= "<p class=\"ghotiEmptyState\">No photos or videos yet.</p>\n";
		}
		if($photos){
			$o .= '<div class="ghotiCrudActions galleryBulk" role="group" aria-label="Bulk actions">'
				.'<label><input type="checkbox" id="gallerySelectAll" /> Select all</label> '
				.'<span role="status">0 selected</span>';
			foreach(array('up'=>'Move up','down'=>'Move down','top'=>'Move to top','bottom'=>'Move to bottom','delete'=>'Delete selected') as $action=>$label){
				$style = $action === 'delete' ? 'ghotiButtonDanger' : 'ghotiButtonSecondary';
				$o .= '<button type="button" class="ghotiButton ghotiButtonCompact '.$style.'" disabled value="'.$action.'" onclick="galleryBulkAction(this,'.$id.')">'.$label.'</button>';
			}
			$o .= '</div>';
		}
		foreach($photos as $photo){
			$pid = (int)$photo['photoId'];
			$serverVideo = str_starts_with($photo['imageUrl'], GALLERY_VIDEO_DIR);
			$filename = gallery_video_filename($photo['imageUrl']);
			$o .= "<article class=\"ghotiGalleryPhotoRow\" data-photo-id=\"".$pid."\">\n";
			$o .= '<input type="checkbox" class="gallerySelectItem" value="'.$pid.'" aria-label="Select entry '.$pid.'" />';
			if($filename === null){
				$o .= "<img class=\"ghotiGalleryPhotoThumb\" src=\"".$esc(gallery_image_src($photo['imageUrl']))."\" alt=\"\" />\n";
			}
			$o .= "<div class=\"ghotiGalleryPhotoFields\">\n";
			if($filename !== null){
				$o .= "<p class=\"ghotiGalleryVideoFile\">".$esc($filename)."</p>\n";
			}
			$o .= "<label class=\"ghotiField\"><span>Caption</span><input type=\"text\" maxlength=\"255\" id=\"photoCaption-".$pid."\" value=\"".$esc($photo['caption'])."\" onchange=\"gallerySaveCaption(".$pid.");\" /></label>\n";
			$o .= "</div>\n";
			$o .= "<div class=\"ghotiCrudActions\">\n";
			$o .= "<button type=\"button\" class=\"ghotiButton ghotiButtonCompact ghotiButtonSecondary\" onclick=\"galleryMovePhoto(".$pid.",-1);\" title=\"Move up\">&#8593;</button>";
			$o .= "<button type=\"button\" class=\"ghotiButton ghotiButtonCompact ghotiButtonSecondary\" onclick=\"galleryMovePhoto(".$pid.",1);\" title=\"Move down\">&#8595;</button>";
			$o .= "<button type=\"button\" class=\"ghotiButton ghotiButtonCompact ghotiButtonDanger\" onclick=\"galleryDeletePhoto(".$pid.($serverVideo ? ',true' : '').");\">".($serverVideo ? 'Remove' : 'Delete')."</button>";
			$o .= "</div>\n";
			$o .= "</article>\n";
		}
		$o .= "</div>\n";
		$o .= "</section>\n";
		return $o;
	}
}
?>
