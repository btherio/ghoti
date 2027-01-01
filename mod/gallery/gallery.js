/*
 * gallery.js - gallery module client.
 *
 * Admin side: gallery manager (list + create), the per-gallery editor
 * (rename, link photos and server videos, upload photos and videos, edit captions,
 * reorder, delete), and a standalone viewer. Photos use the global lightbox
 * in both standalone galleries and [gallery:name] embeds.
 */

/* ================================================================== *
 *  Admin: navigation
 * ================================================================== */

var GALLERY_EDITOR_ID = 0;

function galleryManager(){
	x_getGalleryManager(galleryManager_cb);
}
function galleryManager_cb(result){
	printPage(result);
}
function galleryView(id){
	x_getGalleryById(id, printPage);
}

function galleryEditor(id){
	GALLERY_EDITOR_ID = id;
	x_getGalleryEditor(id, galleryEditor_cb);
}
function galleryEditor_cb(result){
	printPage(result);
}

/* ================================================================== *
 *  Admin: create / edit gallery details
 * ================================================================== */

function galleryNewForm(){
	$("#popup-content").html(
		"<form id=\"galleryNewForm\" class=\"ghotiForm\" action=\"#\" onsubmit=\"galleryAdd(); return false;\">"+
			"<label class=\"ghotiField\"><span>Name (slug)</span><input type=\"text\" id=\"galleryNewName\" maxlength=\"80\" autocomplete=\"off\" placeholder=\"summer-2026\" /></label>"+
			"<p class=\"ghotiHelpText\">Lowercase letters, numbers, _ . - (no spaces). Used in the embed code: <b>[gallery:name]</b>.</p>"+
			"<label class=\"ghotiField\"><span>Title</span><input type=\"text\" id=\"galleryNewTitle\" maxlength=\"120\" placeholder=\"Summer 2026\" /></label>"+
			"<label class=\"ghotiField\"><span>Description</span><input type=\"text\" id=\"galleryNewDescription\" maxlength=\"500\" /></label>"+
			'<label><input type="checkbox" id="galleryNewAllowUserUploads" /> Allow signed-in users to upload photos and videos</label>'+
			'<p class="ghotiHelpText">Uploads are public immediately. Only admins can manage them.</p>'+
			"<div class=\"ghotiFormActions\"><button type=\"submit\" class=\"ghotiButton\">Create Gallery</button></div>"+
		"</form>"
	);
	$("#popupTitle").html("New gallery");
	showPopup();
}

function galleryAdd(){
	var name  = $("#galleryNewName").val();
	var title = $("#galleryNewTitle").val();
	var desc  = $("#galleryNewDescription").val();
	if(!name || !title){
		popupFeedBack("Name and title are required.");
		return;
	}
	x_addGallery(name,title,desc,document.getElementById("galleryNewAllowUserUploads").checked ? 1 : 0,galleryAdd_cb);
}
function galleryAdd_cb(result){
	if(/^\d+$/.test(String(result)) && parseInt(result,10) > 0){
		cancelPopup('popup-bg');
		galleryEditor(parseInt(result,10));
	}else{
		popupFeedBack(result);
	}
}

function gallerySaveDetails(){
	var name  = $("#galleryName").val();
	var title = $("#galleryTitle").val();
	var desc  = $("#galleryDescription").val();
	if(!name || !title){
		pageFeedBack("Name and title are required.");
		return;
	}
	// An unrelated edit in a stale tab must not re-enable revoked access.
	var permission = document.getElementById('galleryAllowUserUploads');
	var change = permission && permission.checked !== permission.defaultChecked ? Number(permission.checked) : null;
	x_editGallery(GALLERY_EDITOR_ID,name,title,desc,change,gallerySaveDetails_cb);
}
function gallerySaveDetails_cb(result){
	if(result === true || result === "1"){
		pageFeedBack("Gallery saved!");
		galleryEditor(GALLERY_EDITOR_ID);
	}else{
		pageFeedBack(result);
	}
}

function galleryDelete(id){
	var confirmation = confirm('Delete this gallery and all its entries?\nUploaded photos and videos will be deleted from the server.');
	if(confirmation){
		x_deleteGallery(id,galleryDelete_cb);
	}
}
function galleryDelete_cb(result){
	if(result === true || result === "1"){
		galleryManager();
	}else{
		pageFeedBack(result);
	}
}

/* ================================================================== *
 *  Admin: gallery items
 * ================================================================== */

function galleryAddPhotoUrl(id){
	var url = $("#galleryPhotoUrl").val();
	if(!url){
		pageFeedBack("Enter an image URL.");
		return;
	}
	x_addPhoto(id,url,"",galleryAddPhotoUrl_cb);
}
function galleryAddPhotoUrl_cb(result){
	if(result === true || result === "1"){
		$("#galleryPhotoUrl").val("");
		galleryEditor(GALLERY_EDITOR_ID);
	}else{
		pageFeedBack(result);
	}
}

function galleryAddServerVideo(id){
	var filename = document.getElementById('galleryVideoFilename').value;
	x_addGalleryVideo(id, filename, galleryPhotoOp_cb);
}

function gallerySaveCaption(photoId){
	var caption = $("#photoCaption-"+photoId).val();
	x_setPhotoCaption(photoId,caption,galleryPhotoOp_cb);
}
function gallerySelection(list, toggle){
	var all = list.querySelector('#gallerySelectAll');
	var boxes = list.querySelectorAll('.gallerySelectItem');
	if(toggle === all){ boxes.forEach(function(box){ box.checked = all.checked; }); }
	var count = list.querySelectorAll('.gallerySelectItem:checked').length;
	all.checked = count === boxes.length;
	all.indeterminate = count > 0 && count < boxes.length;
	list.querySelector('[role="status"]').textContent = count+' selected';
	list.querySelectorAll('.galleryBulk button').forEach(function(button){ button.disabled = !count; });
}

document.addEventListener('change', function(event){
	if(event.target.matches('#gallerySelectAll, .gallerySelectItem')){
		gallerySelection(event.target.closest('#galleryPhotoList'), event.target);
	}
});

async function galleryBulkAction(button, galleryId){
	var list = button.closest('#galleryPhotoList');
	if(list.inert){ return; }
	var action = button.value;
	var ids = Array.from(list.querySelectorAll('.gallerySelectItem:checked'), box => Number(box.value));
	if(!ids.length){ return; }
	if(action === 'delete' && !confirm('Delete '+ids.length+' selected '+(ids.length === 1 ? 'entry' : 'entries')+'?\nUploaded files will be permanently deleted. Server video originals will be kept.')){ return; }
	list.inert = true;
	list.setAttribute('aria-busy','true');
	try{
		var response = await fetch(GHOTI_ASYNC_URL, {
			method:'POST', credentials:'same-origin', headers:{'Content-Type':'application/json'},
			body:JSON.stringify({__ghoti_async:1, fn:'bulkGalleryPhotos', args:[galleryId,action,ids], token:GHOTI_CSRF_TOKEN})
		});
		var data = await response.json();
		if(!list.isConnected){ return; }
		if(!response.ok || !data.ok || !Array.isArray(data.result)){ throw new Error('Bulk action failed'); }
		var rows = new Map(Array.from(list.querySelectorAll('[data-photo-id]'), row => [Number(row.dataset.photoId), row]));
		if(!data.result.length || data.result.some(id => !rows.has(id))){
			galleryRefreshUploads(galleryId, true);
			return;
		}
		// Reuse the rows to keep selections and unsaved editor fields intact.
		data.result.forEach(function(id){ list.append(rows.get(id)); rows.delete(id); });
		rows.forEach(row => row.remove());
		gallerySelection(list);
	}catch(error){
		if(list.isConnected){ pageFeedBack('Could not confirm the bulk action. Refresh the gallery before trying again.'); }
	}finally{
		list.inert = false;
		list.removeAttribute('aria-busy');
		if(list.isConnected){ (button.disabled ? list.querySelector('#gallerySelectAll') : button).focus({preventScroll:true}); }
	}
}

function galleryMovePhoto(photoId,direction){
	x_movePhoto(photoId,direction,galleryPhotoOp_cb);
}
function galleryDeletePhoto(photoId, isVideo){
	var confirmation = confirm(isVideo ? 'Remove this video from the gallery?' : 'Delete this uploaded item or link?\nThis is permanent!');
	if(confirmation){
		x_deletePhoto(photoId,galleryPhotoOp_cb);
	}
}
function galleryPhotoOp_cb(result){
	if(result === true || result === "1"){
		galleryEditor(GALLERY_EDITOR_ID);
	}else if(typeof result === 'string' && result.length){
		pageFeedBack(result);
	}
}

// Delegation works for AJAX navigation, empty galleries and repeated shortcodes.
document.addEventListener('change', function(event){
	var input = event.target;
	if(!input.matches('.ghotiGalleryUploadZone input[type=file]')){ return; }
	galleryUploadQueue(input.closest('[data-upload-gallery]'), Array.from(input.files));
	input.value = '';
});
['dragover','dragleave','drop'].forEach(function(type){
	document.addEventListener(type, function(event){
		var zone = event.target.closest('.ghotiGalleryUploadZone');
		if(!zone){ return; }
		event.preventDefault();
		zone.classList.toggle('ghotiGalleryUploadZoneActive', type === 'dragover');
		if(type === 'drop' && event.dataTransfer){
			galleryUploadQueue(zone.closest('[data-upload-gallery]'), Array.from(event.dataTransfer.files));
		}
	});
});

function galleryRefreshUploads(id, editor){
	// Keep unsaved details, upload feedback and any surrounding page content intact.
	var reload = editor ? x_getGalleryEditor : x_getGalleryById;
	reload(id, function(html){
		var parsed = new DOMParser().parseFromString(html, 'text/html');
		var selector = editor ? '#galleryPhotoList' : '.ghotiGalleryGrid';
		var fresh = parsed.querySelector(selector);
		if(!fresh){ return; }
		document.querySelectorAll('[data-upload-gallery="'+id+'"]').forEach(function(control){
			var container = control.closest(editor ? '#ghotiGalleryEditor' : '.ghotiGalleryPage, .ghotiGalleryInline');
			if(!container){ return; }
			var old = container.querySelector(selector+', .ghotiGalleryEmpty');
			if(old){ old.replaceWith(fresh.cloneNode(true)); }
			var count = container.querySelector('.ghotiGalleryCount');
			if(count){ count.textContent = parsed.querySelector('.ghotiGalleryCount').textContent; }
		});
	});
}

async function galleryUploadQueue(control, files){
	if(!control || !files.length){ return; }
	var input = control.querySelector('input[type=file]');
	if(input.disabled){ return; }
	var id = Number(control.dataset.uploadGallery);
	var progress = control.querySelector('[role=status]');
	var uploaded = 0, errors = [];
	input.disabled = true;
	ghotiProgressBusy(progress, true);
	try{
		for(var i = 0; i < files.length; i++){
			progress.textContent = 'Uploading ' + (i+1) + ' of ' + files.length + '…';
			try{
				await galleryUploadOne(id, files[i]);
				uploaded++;
			}catch(error){
				errors.push(files[i].name + ': ' + error.message);
			}
		}
	}finally{
		input.disabled = false;
		ghotiProgressBusy(progress, false);
	}
	progress.textContent = 'Uploaded ' + uploaded + ' of ' + files.length + '.'
		+ (errors.length ? ' ' + errors.length + ' failed. ' + errors.join(' ') : '');
	if(uploaded && control.isConnected){ galleryRefreshUploads(id, !!control.closest('#ghotiGalleryEditor')); }
}

async function galleryUploadOne(galleryId, file){
	var fd = new FormData();
	fd.append('__ghoti_async','1');
	fd.append('fn','uploadPhoto');
	fd.append('token',GHOTI_CSRF_TOKEN);
	fd.append('args[0]', String(galleryId));
	fd.append('file', file, file.name);
	var resp = await fetch(GHOTI_ASYNC_URL, {method:'POST', credentials:'same-origin', body:fd});
	if(resp.status === 413){ throw new Error('File exceeds the server upload limit.'); }
	var data = await resp.json().catch(function(){ throw new Error('Check the upload size and try again.'); });
	if(!data.ok || typeof data.result !== 'string' || !data.result.startsWith('files/gallery/'+galleryId+'/')){
		throw new Error(data.error || data.result || 'Upload failed.');
	}
}

/* ================================================================== *
 *  Public: lightbox (vanilla JS - no jQuery dependency, works on every
 *  page whether the gallery came from a standalone view or a shortcode)
 * ================================================================== */

var ghotiLightbox = null;

function ghotiLightboxEnsure(){
	if(ghotiLightbox){ return ghotiLightbox; }
	var el = document.createElement('div');
	el.className = 'ghotiLightbox';
	el.setAttribute('role','dialog');
	el.setAttribute('aria-modal','true');
	el.innerHTML =
		'<div class="ghotiLightboxBackdrop"></div>'+
		'<figure class="ghotiLightboxFigure">'+
			'<img class="ghotiLightboxImage" alt="" />'+
			'<figcaption class="ghotiLightboxCaption"></figcaption>'+
		'</figure>'+
		'<button type="button" class="ghotiLightboxNav ghotiLightboxPrev" aria-label="Previous photo">&#8592;</button>'+
		'<button type="button" class="ghotiLightboxNav ghotiLightboxNext" aria-label="Next photo">&#8594;</button>'+
		'<button type="button" class="ghotiLightboxClose" aria-label="Close">&#10005;</button>'+
		'<span class="ghotiLightboxCounter"></span>';
	document.body.appendChild(el);
	ghotiLightbox = {
		el: el,
		items: [],
		index: 0,
		open: false,
		img: el.querySelector('.ghotiLightboxImage'),
		caption: el.querySelector('.ghotiLightboxCaption'),
		counter: el.querySelector('.ghotiLightboxCounter')
	};
	el.querySelector('.ghotiLightboxClose').addEventListener('click', function(){ ghotiLightboxClose(); });
	el.querySelector('.ghotiLightboxPrev').addEventListener('click', function(e){ e.stopPropagation(); ghotiLightboxStep(-1); });
	el.querySelector('.ghotiLightboxNext').addEventListener('click', function(e){ e.stopPropagation(); ghotiLightboxStep(1); });
	el.querySelector('.ghotiLightboxBackdrop').addEventListener('click', function(){ ghotiLightboxClose(); });
	document.addEventListener('keydown', function(e){
		if(!ghotiLightbox || !ghotiLightbox.open){ return; }
		if(e.key === 'Escape'){ ghotiLightboxClose(); }
		else if(e.key === 'ArrowLeft'){ ghotiLightboxStep(-1); }
		else if(e.key === 'ArrowRight'){ ghotiLightboxStep(1); }
	});
	return ghotiLightbox;
}

function ghotiLightboxOpen(items, index){
	var lb = ghotiLightboxEnsure();
	lb.items = items || [];
	lb.index = Math.max(0, Math.min(index || 0, lb.items.length - 1));
	lb.open = true;
	ghotiLightboxShow(lb);
	lb.el.classList.add('ghotiLightboxOpen');
	document.body.classList.add('ghotiLightboxLocked');
}

function ghotiLightboxShow(lb){
	if(!lb.items.length){ return; }
	var item = lb.items[lb.index];
	lb.img.setAttribute('src', item.src);
	lb.img.setAttribute('alt', item.caption || '');
	lb.caption.textContent = item.caption || '';
	lb.counter.textContent = (lb.index + 1) + ' / ' + lb.items.length;
	lb.img.classList.remove('ghotiLightboxImageReady');
	//restart the zoom-in animation
	void lb.img.offsetWidth;
	lb.img.classList.add('ghotiLightboxImageReady');
}

function ghotiLightboxStep(step){
	if(!ghotiLightbox || !ghotiLightbox.open || !ghotiLightbox.items.length){ return; }
	ghotiLightbox.index = (ghotiLightbox.index + step + ghotiLightbox.items.length) % ghotiLightbox.items.length;
	ghotiLightboxShow(ghotiLightbox);
}

function ghotiLightboxClose(){
	if(!ghotiLightbox){ return; }
	ghotiLightbox.open = false;
	ghotiLightbox.el.classList.remove('ghotiLightboxOpen');
	document.body.classList.remove('ghotiLightboxLocked');
	window.setTimeout(function(){ ghotiLightbox.img.removeAttribute('src'); }, 250);
}

//Collect the gallery a clicked item belongs to and open it in context.
function ghotiLightboxFromItem(item){
	var container = item.closest('.ghotiGallery, .ghotiGalleryPage') || document;
	var figures = container.querySelectorAll('.ghotiGalleryItem');
	var items = [];
	var start = 0;
	for(var i = 0; i < figures.length; i++){
		var img = figures[i].querySelector('img');
		if(!img){ continue; }
		if(figures[i] === item){ start = items.length; }
		items.push({ src: img.getAttribute('src'), caption: img.getAttribute('alt') || '' });
	}
	if(!items.length){ return; }
	ghotiLightboxOpen(items, start);
}

document.addEventListener('click', function(e){
	var item = e.target;
	if(!item || item.nodeType !== 1){ return; }
	var figure = item.closest ? item.closest('.ghotiGalleryItem') : null;
	if(figure){ ghotiLightboxFromItem(figure); }
});
