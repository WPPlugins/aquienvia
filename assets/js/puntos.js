/**
 * AquiEnvia en el pago: lista (y mapa, si se puede) de los puntos de entrega cerca de la dirección del comprador.
 * Pago clásico: se monta en cada .aquienvia-puntos que pinta el plugin debajo del método elegido.
 * Pago de bloques: puntos-bloques.js llama a AquienviaPuntos.montar() con su propio contenedor.
 * Al elegir un punto se guarda en la sesión de WooCommerce (?wc-ajax=aquienvia_puntos).
 */
(function () {
  'use strict';
  var C = window.aquienviaPuntos;
  if (!C) {
    return;
  }
  var T = C.textos || {};

  function esc(s) {
    return String(s === null || s === undefined ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }

  function llamar(datos, post) {
    var p = new URLSearchParams();
    Object.keys(datos).forEach(function (k) { p.append(k, datos[k]); });
    p.append('nonce', C.nonce);
    var url = C.url;
    var op = { credentials: 'same-origin' };
    if (post) {
      op.method = 'POST';
      op.body = p;
    } else {
      url += (url.indexOf('?') >= 0 ? '&' : '?') + p.toString();
    }
    return fetch(url, op).then(function (r) { return r.json(); });
  }

  function horario(p) {
    if (!p.horario_semana) {
      return p.horario ? '<small>' + esc(p.horario) + '</small>' : '';
    }
    var h = '<details class="ae-horario"><summary>' + esc(p.horario || T.horario) + '</summary><table>';
    for (var d = 1; d <= 7; d++) {
      if (!(String(d) in p.horario_semana)) {
        continue;
      }
      var v = p.horario_semana[String(d)];
      h += '<tr><td>' + esc(T.dias[d]) + '</td><td>' + esc(v === null ? T.cerrado : v) + '</td></tr>';
    }
    return h + '</table></details>';
  }

  function montar(caja, recargar) {
    var tr = caja.getAttribute('data-transportista');
    if (caja.getAttribute('data-cargado') === tr && !recargar) {
      if (caja._mapa) {
        caja._mapa.invalidateSize();
      }
      return;
    }
    caja.setAttribute('data-cargado', tr);
    var cont = caja.querySelector('.ae-puntos-contenido') || caja;
    cont.innerHTML = '<p class="ae-cargando">' + esc(T.cargando) + '</p>';
    llamar({ accion: 'lista', transportista: tr }, false).then(function (d) {
      if (!d.ok) {
        cont.innerHTML = '<p class="ae-error">' + esc(T.error) + '</p>';
        caja.removeAttribute('data-cargado');
        return;
      }
      if (!d.puntos.length) {
        cont.innerHTML = '<p class="ae-error">' + esc(T.sin_puntos) + '</p>';
        return;
      }
      pintar(caja, cont, tr, d.puntos, d.elegido);
    }).catch(function () {
      cont.innerHTML = '<p class="ae-error">' + esc(T.error) + '</p>';
      caja.removeAttribute('data-cargado');
    });
  }

  function pintar(caja, cont, tr, puntos, elegido) {
    var conCoord = puntos.filter(function (p) { return p.lat !== null && p.lng !== null; });
    var mapa = C.mapa && window.L && conCoord.length > 0;
    var nombre = 'ae_punto_' + tr + '_' + Math.random().toString(36).slice(2, 7);
    var h = '<p>' + esc(T.elige) + '</p>' + (mapa ? '<div class="ae-mapa"></div>' : '') + '<ul class="ae-lista">';
    puntos.forEach(function (p, i) {
      h += '<li><label><input type="radio" name="' + nombre + '" value="' + esc(p.id) + '"' + (p.id === elegido ? ' checked' : '')
        + '> <span class="ae-num">' + (i + 1) + '</span> <strong>' + esc(p.nombre) + '</strong>'
        + (p.km !== null && p.km !== undefined ? ' <span class="ae-km">' + esc(String(p.km).replace('.', ',')) + ' ' + esc(T.km) + '</span>' : '')
        + '<br>' + esc(p.direccion) + ', ' + esc(p.cp) + ' ' + esc(p.poblacion) + '</label>' + horario(p) + '</li>';
    });
    h += '</ul><p class="ae-estado"></p>';
    cont.innerHTML = h;
    var estado = cont.querySelector('.ae-estado');
    var sel = puntos.filter(function (p) { return p.id === elegido; })[0];
    if (sel) {
      estado.innerHTML = esc(T.elegido) + ' <strong>' + esc(sel.nombre) + '</strong>';
    }
    var marcas = {};
    if (mapa) {
      if (caja._mapa) {
        caja._mapa.remove();
      }
      var m = window.L.map(cont.querySelector('.ae-mapa'), { scrollWheelZoom: false });
      window.L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
        maxZoom: 19,
        attribution: '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a>'
      }).addTo(m);
      var limites = [];
      puntos.forEach(function (p, i) {
        if (p.lat === null || p.lng === null) {
          return;
        }
        var mk = window.L.marker([p.lat, p.lng], { title: p.nombre }).addTo(m).bindPopup('<strong>' + (i + 1) + '. ' + esc(p.nombre) + '</strong><br>' + esc(p.direccion));
        mk.on('click', function () { elegir(caja, cont, tr, p.id, true); });
        marcas[p.id] = mk;
        limites.push([p.lat, p.lng]);
      });
      m.fitBounds(limites, { padding: [20, 20], maxZoom: 15 });
      caja._mapa = m;
      setTimeout(function () { m.invalidateSize(); }, 200);
    }
    caja._marcas = marcas;
    Array.prototype.forEach.call(cont.querySelectorAll('input[type="radio"]'), function (r) {
      r.addEventListener('change', function () { elegir(caja, cont, tr, r.value, false); });
    });
  }

  function elegir(caja, cont, tr, id, desdeMapa) {
    if (desdeMapa) {
      Array.prototype.forEach.call(cont.querySelectorAll('input[type="radio"]'), function (r) { r.checked = r.value === id; });
    }
    if (caja._marcas && caja._marcas[id]) {
      caja._marcas[id].openPopup();
    }
    var estado = cont.querySelector('.ae-estado');
    llamar({ accion: 'elegir', transportista: tr, punto: id }, true).then(function (d) {
      estado.innerHTML = d.ok ? esc(T.elegido) + ' <strong>' + esc(d.punto.nombre) + '</strong>' : '<span class="ae-error">' + esc(T.error) + '</span>';
    }).catch(function () {
      estado.innerHTML = '<span class="ae-error">' + esc(T.error) + '</span>';
    });
  }

  function revisar() {
    Array.prototype.forEach.call(document.querySelectorAll('.aquienvia-puntos[data-transportista]'), function (caja) {
      montar(caja, false);
    });
  }

  window.AquienviaPuntos = { montar: montar };
  document.addEventListener('DOMContentLoaded', revisar);
  if (window.jQuery) {
    // El pago clásico vuelve a pintar los métodos de envío cada vez que cambia algo
    window.jQuery(document.body).on('updated_checkout', revisar);
  }
  if (document.readyState !== 'loading') {
    revisar();
  }
})();
