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
