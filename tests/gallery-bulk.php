<?php
if(PHP_SAPI !== 'cli'){ http_response_code(404); exit; }
// php -d extension=pdo_sqlite tests/gallery-bulk.php
chdir(dirname(__DIR__));
require 'ghoti.php';
require 'mod/gallery/gallery.db.php';
require 'mod/gallery/gallery.async.php';
function isAdmin($uid){ return $uid === 1; }
function checkBulk($ok, $message){ if(!$ok){ throw new RuntimeException($message); } }
ghoti::$ghotiLog = 'php://memory';
$db = new class extends gallerydb {
	public $connection;
	public function __construct(){ $this->connection = new PDO('sqlite::memory:'); }
	protected function db(){ return $this->connection; }
};
$db->connection->exec("CREATE TABLE gallery_photos(photoId INTEGER PRIMARY KEY, galleryId INTEGER, imageUrl TEXT DEFAULT 'https://example.test/a.jpg', caption TEXT DEFAULT '', sortOrder INTEGER)");
$db->connection->exec('INSERT INTO gallery_photos(photoId,galleryId,sortOrder) VALUES (1,1,1),(2,1,2),(3,1,2),(4,1,5),(5,1,6),(6,2,1)');
$_SESSION = array('loggedIn'=>true, 'userId'=>2, 'galleryObj'=>(object)array('gallerydb'=>$db));
checkBulk(ghoti_async_is_registered('bulkGalleryPhotos'), 'Missing gallery bulk endpoint');
checkBulk(bulkGalleryPhotos(1, 'delete', array(1)) === false, 'Non-admin deletion');
$_SESSION['userId'] = 1;
foreach(array(array(),array(1,6),array(1,1),array(1,99),array('2x'),array(array(1))) as $ids){
	checkBulk(bulkGalleryPhotos(1, 'delete', $ids) === false, 'Invalid selection accepted');
}
checkBulk(bulkGalleryPhotos(1, 'unknown', array(2)) === false, 'Unknown action accepted');
$ui = new galleryui();
$html = $ui->printEditor(array('galleryId'=>1,'name'=>'test','title'=>'Test','description'=>''), $db->getPhotos(1));
checkBulk(substr_count($html, 'class="gallerySelectItem"') === 5 && str_contains($html, 'gallerySelectAll'), 'Missing editor selection');
foreach(array(
	array('up',array(5,3,2),array(2,3,1,5,4)),
	array('up',array(2,3),array(2,3,1,5,4)),
	array('down',array(2,3,4),array(1,2,3,5,4)),
	array('top',array(4,2),array(2,4,1,3,5)),
	array('bottom',array(1,2),array(4,3,5,2,1)),
	array('delete',array(3,2),array(4,5,1)),
	array('delete',array(4,5,1),array())
) as [$action,$ids,$expected]){
	checkBulk(bulkGalleryPhotos(1,$action,$ids) === $expected, 'Incorrect response: '.$action);
	checkBulk(array_column($db->getPhotos(1),'photoId') === $expected, 'Incorrect saved order: '.$action);
	checkBulk(array_column($db->getPhotos(2),'photoId') === array(6), 'Other gallery changed');
}
echo "PASS: gallery bulk actions\n";
