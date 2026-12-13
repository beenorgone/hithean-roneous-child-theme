<?php do_action('hithean_before_product_chat_ctas'); ?>
<div id="section-product-ctas" class="b-single-product-ctas" style="">
	<button type="button" class="button--light-blue hithean-chat-trigger" aria-haspopup="dialog" aria-controls="hithean-chat-dialog" aria-expanded="false">
        <span class="hithean-chat-logos" aria-hidden="true"><span class="hithean-chat-logo hithean-chat-logo--facebook">f</span><span class="hithean-chat-logo hithean-chat-logo--zalo">Zalo</span></span>
        Chat với The An
    </button>
    <dialog id="hithean-chat-dialog" class="hithean-offers-dialog hithean-chat-dialog" aria-labelledby="hithean-chat-title">
        <div class="hithean-offers-dialog__head">
            <h3 id="hithean-chat-title">Chọn kênh của nhãn hàng:</h3>
            <button type="button" class="hithean-offers-dialog__close" data-chat-close aria-label="Đóng">×</button>
        </div>
        <div class="hithean-chat-channels">
            <a href="https://m.me/61558663706094" target="_blank" rel="noopener noreferrer"><span class="hithean-chat-logo hithean-chat-logo--facebook" aria-hidden="true">f</span>Facebook<span class="hithean-chat-arrow" aria-hidden="true">→</span></a>
            <a href="https://zalo.me/1149498053781718406" target="_blank" rel="noopener noreferrer"><span class="hithean-chat-logo hithean-chat-logo--zalo" aria-hidden="true">Zalo</span>Zalo OA<span class="hithean-chat-arrow" aria-hidden="true">→</span></a>
        </div>
    </dialog>
	<?php do_action('hithean_after_product_chat_cta'); ?>
	<!--a target="_blank" style="margin-top: 20px;" class="button--dark-blue-reverse" href="https://hithean.com/he-thong-phan-phoi/"><i class="ti-location-pin"></i>Điểm bán</a-->
</div>

<!-- Use code below in add to cart templates: simple.php, variable.php, grouped.php, external.php OR meta.php
include("product-ctas.php");
-->
