<?php
/**
 * Course flyer preview for a registration page.
 * Expects $course_details['course_flyer'] and APP_URL.
 */
$flyerRelative = trim((string) ($course_details['course_flyer'] ?? ''));
$flyerAbsolute = $flyerRelative !== '' ? dirname(__DIR__) . '/' . ltrim(str_replace('\\', '/', $flyerRelative), '/') : '';
if ($flyerRelative === '' || !is_file($flyerAbsolute)) {
    return;
}
$flyerUrl = rtrim(APP_URL, '/') . '/' . ltrim(str_replace('\\', '/', $flyerRelative), '/');
$flyerName = (string) ($course_details['course_name'] ?? 'Course');
?>
<section class="form-section" id="courseFlyer">
    <div class="section-header">
        <div class="section-icon"><i class="fas fa-image"></i></div>
        <div class="section-heading">
            <h2>Course flyer</h2>
            <p>View the programme flyer before you register</p>
        </div>
    </div>
    <div style="text-align:center;">
        <img src="<?php echo htmlspecialchars($flyerUrl); ?>"
             alt="<?php echo htmlspecialchars($flyerName); ?> flyer"
             style="max-width:100%;height:auto;border-radius:12px;box-shadow:0 8px 24px rgba(0,0,0,.15);cursor:pointer;"
             onclick="openCourseFlyerModal(this.src)">
        <div style="margin-top:16px;display:flex;flex-wrap:wrap;gap:12px;justify-content:center;">
            <a href="<?php echo htmlspecialchars($flyerUrl); ?>" download class="btn btn-primary" style="display:inline-flex;align-items:center;gap:8px;">
                <i class="fas fa-download"></i> Download flyer
            </a>
            <button type="button" class="btn btn-secondary" onclick="openCourseFlyerModal('<?php echo htmlspecialchars($flyerUrl, ENT_QUOTES, 'UTF-8'); ?>')">
                <i class="fas fa-expand"></i> View full size
            </button>
        </div>
    </div>
</section>
<div id="courseFlyerModal" style="display:none;position:fixed;z-index:10000;left:0;top:0;width:100%;height:100%;overflow:auto;background:rgba(0,0,0,.9);" onclick="closeCourseFlyerModal()">
    <span style="position:absolute;top:16px;right:28px;color:#fff;font-size:40px;cursor:pointer;z-index:10001;">&times;</span>
    <img id="courseFlyerModalImage" alt="" style="margin:50px auto;display:block;max-width:90%;max-height:85vh;border-radius:8px;" onclick="event.stopPropagation();">
</div>
<script>
function openCourseFlyerModal(imageSrc) {
    var modal = document.getElementById('courseFlyerModal');
    var image = document.getElementById('courseFlyerModalImage');
    if (!modal || !image) return;
    image.src = imageSrc;
    modal.style.display = 'block';
    document.body.style.overflow = 'hidden';
}
function closeCourseFlyerModal() {
    var modal = document.getElementById('courseFlyerModal');
    if (!modal) return;
    modal.style.display = 'none';
    document.body.style.overflow = '';
}
document.addEventListener('keydown', function (event) {
    if (event.key === 'Escape') closeCourseFlyerModal();
});
</script>
