/* Hace clicables las estrellas del resumen de la ficha para bajar a las reseñas. */
(function(){
	var r = document.querySelector('.woocommerce-product-rating .star-rating');
	if (!r) return;
	r.style.cursor = 'pointer';
	r.setAttribute('role','button');
	r.setAttribute('tabindex','0');
	function ir(e){
		if (e) e.preventDefault();
		var link = document.querySelector('.woocommerce-product-rating a.woocommerce-review-link') || document.querySelector('a[href="#reviews"], a[href="#tab-title-reviews"]');
		if (link) link.click();
		var t = document.getElementById('reviews') || document.getElementById('tab-reviews') || document.getElementById('comments');
		if (t) t.scrollIntoView({behavior:'smooth', block:'start'});
	}
	r.addEventListener('click', ir);
	r.addEventListener('keydown', function(e){ if (e.key==='Enter' || e.key===' ') ir(e); });
})();
