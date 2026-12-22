{{-- Product photo gallery shared by the product and custom print pages.
     Expects $product, $images (a collection of URLs) and optionally
     $returnWindowDays (shows the returns badge when set). --}}
<div class="pdp-gallery">
  <div class="pdp-gallery-stage">
    <div class="pdp-gallery-main" data-gallery-zoom
         @if ($images->isNotEmpty()) role="button" tabindex="0" aria-label="View larger image" @endif>
      @if ($images->isNotEmpty())
        <img src="{{ $images->first() }}" alt="{{ $product->title }}" data-gallery-main
             fetchpriority="high" decoding="async">
      @else
        <div class="ph-icon-wrap" style="width:100%;height:100%" role="img" aria-label="No image available for {{ $product->title }}" data-gallery-main>
          <i class="bi bi-box-seam" aria-hidden="true"></i>
        </div>
      @endif
      @if ($returnWindowDays ?? null)
        <svg class="pdp-return-badge" viewBox="0 0 100 100" role="img" aria-label="{{ $returnWindowDays }}-day returns">
          <defs>
            <path id="returnBadgeTop" d="M 17 50 A 33 33 0 0 1 83 50" />
            <path id="returnBadgeBottom" d="M 9 50 A 41 41 0 0 0 91 50" />
          </defs>
          <circle cx="50" cy="50" r="50" fill="#fff" />
          <circle cx="50" cy="50" r="46" fill="none" stroke="currentColor" stroke-width="1.5" />
          <g fill="currentColor" font-weight="700" text-anchor="middle">
            <text font-size="13"><textPath href="#returnBadgeTop" startOffset="50%">{{ $returnWindowDays }}-DAY</textPath></text>
            <text font-size="13"><textPath href="#returnBadgeBottom" startOffset="50%">RETURNS</textPath></text>
            <text x="50" y="59" font-size="26" font-weight="800">{{ $returnWindowDays }}</text>
          </g>
        </svg>
      @endif
    </div>

    @if ($images->count() + ($product->video_path ? 1 : 0) > 1)
      <button type="button" class="pdp-gallery-arrow pdp-gallery-arrow--prev" data-gallery-step="-1" aria-label="Previous image">
        <i class="bi bi-chevron-left" aria-hidden="true"></i>
      </button>
      <button type="button" class="pdp-gallery-arrow pdp-gallery-arrow--next" data-gallery-step="1" aria-label="Next image">
        <i class="bi bi-chevron-right" aria-hidden="true"></i>
      </button>
    @endif
  </div>

  <div class="pdp-gallery-thumbs" role="group" aria-label="Product image and video thumbnails">
    @foreach ($images as $image)
      <button type="button" class="pdp-gallery-thumb @if ($loop->first) active @endif"
              data-gallery-thumb data-type="image" data-image="{{ $image }}"
              aria-label="Show image {{ $loop->iteration }} of {{ $images->count() }}"
              aria-pressed="{{ $loop->first ? 'true' : 'false' }}">
        <img src="{{ $image }}" alt="{{ $product->title }} — view {{ $loop->iteration }}" loading="lazy" decoding="async">
      </button>
    @endforeach

    @if ($product->video_path)
      <button type="button" class="pdp-gallery-thumb pdp-gallery-thumb--video"
              data-gallery-thumb data-type="video" data-video="{{ asset('storage/'.$product->video_path) }}"
              aria-label="Play product video" aria-pressed="false">
        <img src="{{ $images->first() }}" alt="Product video thumbnail" loading="lazy" decoding="async">
        <span class="pdp-gallery-thumb__play" aria-hidden="true"><i class="bi bi-play-fill"></i></span>
      </button>
    @endif
  </div>
</div>

<div class="pdp-lightbox" data-pdp-lightbox aria-hidden="true">
  <button type="button" class="pdp-lightbox__close" data-pdp-lightbox-close aria-label="Close image viewer">
    <i class="bi bi-x-lg" aria-hidden="true"></i>
  </button>
  <img src="" alt="" data-pdp-lightbox-img>
</div>

<script>
  // Picking a variant swaps the main photo to that variant's own chosen
  // image (previously it never changed, so choosing "Black" could still
  // show a white product photo) — the image an admin picked for that
  // variant always wins as the main photo.
  window.showGalleryImage = function (url) {
    if (!url) return;
    var thumbs = Array.prototype.slice.call(document.querySelectorAll('[data-gallery-thumb]'));
    var match = thumbs.find(function (t) { return t.dataset.image === url; });
    var main = document.querySelector('[data-gallery-main]');

    // The video thumb swaps the main <img> for a <video>; clicking an
    // image thumb swaps it back.
    if (main && main.tagName === 'VIDEO') {
      var imageThumb = match || thumbs.find(function (t) { return t.dataset.type === 'image'; });
      if (imageThumb) imageThumb.click();
      main = document.querySelector('[data-gallery-main]');
    }
    if (!main || main.tagName !== 'IMG') return;
    // On first load this runs before main.js: the photo is just set.
    if (window.slideGalleryImage) {
      var current = thumbs.findIndex(function (t) { return t.classList.contains('active'); });
      window.slideGalleryImage(main, url, match && thumbs.indexOf(match) < current ? -1 : 1);
    } else {
      main.src = url;
    }

    // A variant photo that isn't in the gallery leaves no thumb highlighted.
    thumbs.forEach(function (t) {
      t.classList.toggle('active', t === match);
      t.setAttribute('aria-pressed', t === match ? 'true' : 'false');
    });
    if (match) {
      var strip = match.parentElement;
      strip.scrollLeft = match.offsetLeft - (strip.clientWidth - match.offsetWidth) / 2;
    }
  };
</script>
