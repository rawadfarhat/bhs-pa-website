(() => {
  const info = (event, level = 3) => window.AppDebug?.info("browser", event, level);
  const maxDownloads = 3;

  document.querySelectorAll(".event-gallery-block[data-event-gallery]").forEach((gallery) => {
    info("website.gallery.initialize", 1);
    const strip = gallery.querySelector(".event-thumbnail-strip");
    const dialog = gallery.querySelector(".event-gallery-dialog");
    const initialData = gallery.querySelector("[data-gallery-initial]");
    if (!dialog || !initialData) {
      window.AppDebug?.warning("browser", "website.gallery.markup.unavailable");
      return;
    }
    const viewerStrip = dialog.querySelector(".event-gallery-dialog-thumbs");
    const selectedPhoto = dialog.querySelector(".event-gallery-photo");
    const caption = dialog.querySelector("figcaption");
    const fullSize = dialog.querySelector("[data-gallery-large]");
    const previous = dialog.querySelector("[data-gallery-previous]");
    const next = dialog.querySelector("[data-gallery-next]");
    const more = gallery.querySelector("[data-gallery-more]");
    const status = gallery.querySelector("[data-gallery-status]");
    const total = Number(gallery.dataset.total);
    const pageSize = Number(gallery.dataset.pageSize);
    const initial = JSON.parse(initialData.textContent);
    const pages = new Map([[0, Promise.resolve(initial)]]);
    const pending = [];
    let active = 0;
    let shown = 0;
    let current = 0;
    let selection = 0;
    let opener = null;
    let scrollRetry = true;

    const photoUrl = (photo, variant) => {
      const target = new URL(gallery.dataset.photoUrl, document.baseURI);
      target.searchParams.set("id", photo.id);
      target.searchParams.set("variant", variant);
      if (variant === "thumbnail" && photo.thumbnail_version) {
        target.searchParams.set("v", photo.thumbnail_version.slice(0, 16));
      }
      return target.href;
    };

    function drain() {
      while (active < maxDownloads && pending.length > 0) {
        const { image, url } = pending.shift();
        if (!image.isConnected) {
          info("website.gallery.download.discarded", 10);
          continue;
        }
        active++;
        info("website.gallery.download.start", 10);
        const finish = (event) => {
          image.removeEventListener("load", finish);
          image.removeEventListener("error", finish);
          const container = image.parentElement;
          const failed = event.type === "error";
          if (failed) window.AppDebug?.warning("browser", "website.gallery.image.unavailable");
          else info("website.gallery.download.complete", 10);
          if (container) {
            container.classList.remove("is-loading");
            container.classList.toggle("has-error", failed);
            container.setAttribute("aria-busy", "false");
            container.querySelector(".event-photo-loading").textContent = failed ? "Photo could not be loaded" : "";
          }
          active--;
          drain();
        };
        image.addEventListener("load", finish);
        image.addEventListener("error", finish);
        image.src = url;
      }
    }

    function enqueue(image, url, priority = false) {
      if (priority) pending.unshift({ image, url });
      else pending.push({ image, url });
      drain();
    }

    function makeImage(container, alt, width, height, url) {
      info("website.gallery.image.prepare", 10);
      const image = document.createElement("img");
      image.alt = alt;
      if (width) image.width = width;
      if (height) image.height = height;
      image.decoding = "async";
      image.dataset.gallerySrc = url;
      const overlay = document.createElement("span");
      overlay.className = "event-photo-loading";
      overlay.setAttribute("role", "status");
      overlay.textContent = "Loading photo…";
      container.classList.add("is-loading");
      container.classList.remove("has-error");
      container.setAttribute("aria-busy", "true");
      container.replaceChildren(image, overlay);
      return image;
    }

    const observer = typeof IntersectionObserver === "function" ? new IntersectionObserver((entries) => {
      for (const entry of entries) {
        if (!entry.isIntersecting) continue;
        observer.unobserve(entry.target);
        const image = entry.target.querySelector("img");
        enqueue(image, image.dataset.gallerySrc);
      }
    }, { rootMargin: "120px" }) : null;

    function loadPage(offset) {
      if (!pages.has(offset)) {
        info("website.gallery.page.start", 3);
        const address = new URL(gallery.dataset.pageUrl, document.baseURI);
        address.searchParams.set("offset", offset);
        pages.set(offset, fetch(address).then(async (response) => {
          if (response.status === 404) {
            window.AppDebug?.warning("browser", "website.gallery.page.unavailable");
            return [];
          }
          if (!response.ok) throw new Error("Gallery page request failed");
          const { photos } = await response.json();
          info("website.gallery.page.complete", 3);
          return photos;
        }).catch((error) => {
          pages.delete(offset);
          window.AppDebug?.error("browser", "website.gallery.page.failed");
          throw error;
        }));
      }
      return pages.get(offset);
    }

    const photoAt = async (index) => {
      const offset = Math.floor(index / pageSize) * pageSize;
      return (await loadPage(offset))[index - offset];
    };

    function thumbnail(photo, index, inViewer) {
      const button = document.createElement("button");
      const description = `${gallery.dataset.eventName} photo ${index + 1}`;
      button.type = "button";
      button.setAttribute("aria-label", `${inViewer ? "Show" : "Open"} ${description}`);
      if (inViewer) {
        button.dataset.dialogGalleryIndex = index;
        button.setAttribute("aria-current", String(index === current));
        button.addEventListener("click", () => show(index));
      } else {
        button.className = "event-gallery-thumb";
        button.dataset.galleryIndex = index;
        button.addEventListener("click", () => {
          opener = button;
          dialog.showModal();
          show(index);
        });
      }
      makeImage(button, inViewer ? "" : description, inViewer ? 120 : 480, inViewer ? 80 : 320, photoUrl(photo, "thumbnail"));
      return button;
    }

    function append(photos) {
      info("website.gallery.strip.render", 8);
      for (const photo of photos) {
        const button = thumbnail(photo, shown++, false);
        strip.append(button);
        if (observer) observer.observe(button);
        else {
          const image = button.querySelector("img");
          enqueue(image, image.dataset.gallerySrc);
        }
      }
      more.hidden = shown >= total;
    }

    async function loadMore() {
      if (more.disabled || more.hidden) return;
      const offset = shown;
      const returnFocus = document.activeElement === more;
      scrollRetry = true;
      more.disabled = true;
      status.textContent = "Loading more photos…";
      try {
        const photos = await loadPage(offset);
        append(photos);
        if (photos.length < pageSize) more.hidden = true;
        if (returnFocus) strip.children[offset]?.focus();
        status.textContent = photos.length ? "" : "No more photos are available.";
      } catch {
        scrollRetry = false;
        status.textContent = "Photos could not be loaded. Try again.";
      } finally {
        more.disabled = false;
      }
    }

    async function show(index) {
      const request = ++selection;
      current = (index + total) % total;
      const selected = current;
      const focusStrip = viewerStrip.contains(document.activeElement);
      info("website.gallery.viewer.select", 3);
      selectedPhoto.replaceChildren();
      viewerStrip.replaceChildren();
      fullSize.hidden = true;
      fullSize.removeAttribute("href");
      caption.textContent = `Loading photo ${selected + 1} of ${total}…`;
      try {
        const photo = await photoAt(selected);
        if (request !== selection) return;
        if (!photo) {
          window.AppDebug?.warning("browser", "website.gallery.selection.unavailable");
          caption.textContent = "Photo is no longer available.";
          return;
        }
        const description = `${gallery.dataset.eventName} photo ${selected + 1}`;
        const image = makeImage(selectedPhoto, description, 0, 0, photoUrl(photo, "medium"));
        enqueue(image, image.dataset.gallerySrc, true);
        fullSize.href = photoUrl(photo, "large");
        fullSize.hidden = false;
        caption.textContent = `${selected + 1} of ${total}`;

        const first = Math.min(Math.max(0, selected - 2), Math.max(0, total - 5));
        const indexes = Array.from({ length: Math.min(5, total) }, (_, position) => first + position);
        const visiblePhotos = await Promise.all(indexes.map(photoAt));
        if (request !== selection) return;
        visiblePhotos.forEach((item, position) => {
          if (!item) return;
          const button = thumbnail(item, indexes[position], true);
          viewerStrip.append(button);
          const preview = button.querySelector("img");
          enqueue(preview, preview.dataset.gallerySrc);
        });
        if (focusStrip) viewerStrip.querySelector('[aria-current="true"]')?.focus();
        info("website.gallery.viewer.ready", 3);
      } catch {
        if (request !== selection) return;
        if (!fullSize.hasAttribute("href")) caption.textContent = "Photo could not be loaded. Try another photo.";
        else viewerStrip.replaceChildren();
      }
    }

    previous.disabled = next.disabled = total < 2;
    append(initial);
    more.addEventListener("click", loadMore);
    strip.addEventListener("scroll", () => {
      if (scrollRetry && strip.scrollLeft > 0 && strip.scrollWidth - strip.scrollLeft - strip.clientWidth < 160) loadMore();
    }, { passive: true });
    dialog.querySelector("[data-gallery-close]").addEventListener("click", () => dialog.close());
    previous.addEventListener("click", () => show(current - 1));
    next.addEventListener("click", () => show(current + 1));
    dialog.addEventListener("click", (event) => { if (event.target === dialog) dialog.close(); });
    dialog.addEventListener("keydown", (event) => {
      if (event.key === "ArrowLeft") { event.preventDefault(); show(current - 1); }
      if (event.key === "ArrowRight") { event.preventDefault(); show(current + 1); }
    });
    dialog.addEventListener("close", () => {
      selection++;
      selectedPhoto.replaceChildren();
      viewerStrip.replaceChildren();
      opener?.focus({ preventScroll: true });
      info("website.gallery.viewer.closed", 8);
    });
    info("website.gallery.ready", 1);
  });
})();
