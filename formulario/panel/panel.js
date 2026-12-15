// Panel Tegia Legal: dibuja el código QR de la verificación en dos pasos (solo en la página de configuración).
(function () {
  'use strict';
  var caja = document.getElementById('qr');
  if (!caja || typeof qrcode !== 'function') return;
  var q = qrcode(0, 'M');
  q.addData(caja.getAttribute('data-uri'));
  q.make();
  var img = document.createElement('img');
  img.src = q.createDataURL(6, 12);
  img.alt = 'Código QR para la app de verificación';
  img.width = 228;
  img.height = 228;
  caja.appendChild(img);
})();

// Botones "Copiar": copian el texto del elemento cuyo id indica data-copiar (publicaciones aprobadas, llave de los agentes).
(function () {
  'use strict';
  var botones = document.querySelectorAll('[data-copiar]');
  Array.prototype.forEach.call(botones, function (b) {
    b.addEventListener('click', function () {
      var el = document.getElementById(b.getAttribute('data-copiar'));
      if (!el || !navigator.clipboard) return;
      navigator.clipboard.writeText(el.innerText.trim()).then(function () {
        var antes = b.textContent;
        b.textContent = 'Copiado';
        b.classList.add('copiado');
        setTimeout(function () { b.textContent = antes; b.classList.remove('copiado'); }, 2000);
      });
    });
  });
})();
