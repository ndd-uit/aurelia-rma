(() => {
  if (typeof HTMLDialogElement === 'undefined' || !HTMLDialogElement.prototype.showModal) return;
  document.querySelectorAll('.aur-proof .aur-open').forEach(link => {
    link.addEventListener('click', event => {
      if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
      event.preventDefault();
      const modal = document.createElement('dialog');
      modal.setAttribute('aria-label', link.textContent);
      modal.style.cssText = 'margin:auto;width:fit-content;max-width:94vw;max-height:92vh;box-sizing:border-box;background:white;color:#40271e;padding:16px;border:1px solid #dccbbb;border-radius:14px;overflow:auto;box-shadow:0 16px 90px #23170e55';
      const bar = document.createElement('div');
      bar.style.cssText = 'display:flex;align-items:center;justify-content:space-between;gap:16px;margin-bottom:12px;flex-wrap:wrap';
      const close = document.createElement('button');
      close.type = 'button';
      close.className = 'button';
      close.textContent = 'Đóng';
      close.addEventListener('click', () => modal.close());
      bar.append(link.parentElement.querySelector('.aur-download').cloneNode(true), close);
      const photo = new Image();
      photo.alt = link.textContent;
      photo.style.cssText = 'display:block;max-width:100%;max-height:65vh;width:auto;height:auto;object-fit:contain;margin:auto';
      photo.onerror = () => photo.replaceWith('Không thể xem ảnh. Hãy tải lại trang để kiểm tra quyền truy cập.');
      photo.src = link.href;
      const caption = document.createElement('div');
      caption.textContent = link.textContent;
      caption.style.cssText = 'overflow-wrap:anywhere;font-size:14px;margin-top:10px';
      modal.append(bar, photo, caption);
      modal.addEventListener('close', () => {modal.remove(); link.focus();}, {once:true});
      document.body.append(modal);
      modal.showModal();
      close.focus();
    });
  });
})();
