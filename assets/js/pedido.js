/**
 * AquiEnvia en la caja del pedido de WooCommerce: opciones de envío de la API, punto de entrega, crear, cancelar y
 * actualizar. Todas las llamadas van a admin-ajax.php (acciones aquienvia_*): el token de AquiEnvia no sale al navegador.
 */
(function () {
  'use strict';
  var caja = document.getElementById('aquienvia-pedido');
  if (!caja || caja.getAttribute('data-listo')) {
    return;
  }
  caja.setAttribute('data-listo', '1');
  var CFG = window.aquienviaPedido || {};
  var T = CFG.textos || {};
  var ajax = CFG.ajax;
  var idOrder = caja.getAttribute('data-order');
  var puntoComprador = caja.getAttribute('data-punto') || '';
  var puntoCpComprador = caja.getAttribute('data-punto-cp') || '';
  var mensaje = caja.querySelector('.ae-mensaje');
  var datos = null;

  function esc(s) {
    return String(s === null || s === undefined ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }

  function euros(n) {
    return Number(n || 0).toFixed(2).replace('.', ',') + ' €';
  }

  function llamar(accion, campos) {
    var f = new FormData();
    f.append('action', 'aquienvia_' + accion);
    f.append('nonce', CFG.nonce);
    f.append('id_order', idOrder);
    Object.keys(campos || {}).forEach(function (k) {
      f.append(k, campos[k]);
    });
    return fetch(ajax, { method: 'POST', body: f, credentials: 'same-origin' }).then(function (r) {
      return r.json();
    });
  }

  function aviso(texto, tipo, enlace) {
    if (!mensaje) {
      return;
    }
    mensaje.innerHTML = texto ? '<div class="notice notice-' + (tipo === 'danger' || !tipo ? 'error' : tipo) + ' inline"><p>' + esc(texto)
      + (enlace ? ' <a href="' + esc(enlace) + '" target="_blank" rel="noopener">' + esc(T.ir_monedero) + '</a>' : '') + '</p></div>' : '';
  }

  function trDe(o) {
    var n = String(o.transportista || '').toLowerCase();
    if (n.indexOf('correos') >= 0 && n.indexOf('express') < 0) {
      return 'correos';
    }
    if (n.indexOf('gls') >= 0) {
      return 'gls';
    }
    if (n.indexOf('ups') >= 0) {
      return 'ups';
    }
    return '';
  }

  function fecha(f) {
    if (!f) {
      return '';
    }
    var p = String(f).split('-');
    return p.length === 3 ? p[2] + '/' + p[1] : f;
  }

  /* ---------------------------------------------------------------- opciones */

  function verOpciones(paquete) {
    var zona = caja.querySelector('.ae-opciones');
    zona.innerHTML = '<p class="text-muted">' + esc(T.cargando) + '</p>';
    aviso('');
    llamar('opciones', paquete || {}).then(function (d) {
      datos = d;
      pintar(zona, d);
    }).catch(function (e) {
      zona.innerHTML = '';
      aviso(T.error + ' ' + e);
    });
  }

  function pintar(zona, d) {
    var p = d.paquete || {};
    var h = '<div class="form-inline ae-paquete">'
      + '<label>' + esc(T.peso) + ' <input type="text" size="5" name="peso" value="' + esc(p.peso) + '"></label> '
      + '<label>' + esc(T.medidas) + ' <input type="text" size="4" name="largo" value="' + esc(p.largo) + '"> × '
      + '<input type="text" size="4" name="ancho" value="' + esc(p.ancho) + '"> × '
      + '<input type="text" size="4" name="alto" value="' + esc(p.alto) + '"></label> '
      + '<button type="button" class="button ae-recalcular">' + esc(T.recalcular) + '</button></div>';
    if (!d.ok) {
      zona.innerHTML = h;
      enlazarPaquete(zona);
      aviso(d.error || d.mensaje);
      return;
    }
    if (d.motivo) {
      h += '<div class="notice notice-info inline"><p>' + esc(d.motivo) + '</p></div>';
    }
    h += '<div class="table-responsive"><table class="widefat striped ae-ofertas"><thead><tr><th></th><th>' + esc(T.transportista) + '</th><th>' + esc(T.recogida)
      + '</th><th>' + esc(T.entrega) + '</th><th>' + esc(T.plazo) + '</th><th>' + esc(T.fechas) + '</th><th class="text-right">' + esc(T.precio) + '</th></tr></thead><tbody>';
    (d.ofertas || []).forEach(function (o) {
      var sug = o.id === d.sugerida;
      h += '<tr class="' + (sug ? 'ae-sugerida' : '') + '"><td><input type="radio" name="ae_oferta" value="' + esc(o.id) + '"' + (sug ? ' checked' : '') + '></td>'
        + '<td><strong>' + esc(o.transportista) + '</strong> · ' + esc(o.servicio) + (sug ? ' <span class="ae-regla">' + esc(T.regla) + '</span>' : '')
        + ((o.avisos || []).length ? '<br><small class="text-muted">' + esc(o.avisos.join(' ')) + '</small>' : '') + '</td>'
        + '<td>' + esc(o.recogida === 'oficina' ? T.oficina : T.domicilio) + '</td>'
        + '<td>' + esc(o.entrega === 'punto' ? T.punto : T.domicilio) + '</td>'
        + '<td>' + esc(o.plazo) + '</td>'
        + '<td>' + esc(o.recogida_fecha ? fecha(o.recogida_fecha) : '—') + ' / ' + esc(fecha(o.entrega_desde)) + (o.entrega_hasta && o.entrega_hasta !== o.entrega_desde ? '–' + esc(fecha(o.entrega_hasta)) : '') + '</td>'
        + '<td class="text-right"><strong>' + euros(o.total) + '</strong> <small>' + esc(T.con_iva) + '</small><br><small>' + euros(o.base) + ' ' + esc(T.sin_iva) + '</small></td></tr>';
    });
    h += '</tbody></table></div>';
    h += '<div class="ae-punto" style="display:none"></div>';
    h += '<div class="form-inline"><label>' + esc(T.contenido) + ' <input type="text" name="contenido" size="30" maxlength="100"></label> '
      + '<button type="button" class="button button-primary ae-crear">' + esc(T.crear) + '</button></div>';
    zona.innerHTML = h;
    enlazarPaquete(zona);
    Array.prototype.forEach.call(zona.querySelectorAll('input[name="ae_oferta"]'), function (r) {
      r.addEventListener('change', function () { verPunto(zona); });
    });
    zona.querySelector('.ae-crear').addEventListener('click', function () { crear(zona); });
    verPunto(zona);
  }

  function paqueteDe(zona) {
    var p = {};
    ['peso', 'largo', 'ancho', 'alto'].forEach(function (k) {
      var i = zona.querySelector('input[name="' + k + '"]');
      p[k] = i ? i.value : '';
    });
    return p;
  }

  function enlazarPaquete(zona) {
    var b = zona.querySelector('.ae-recalcular');
    if (b) {
      b.addEventListener('click', function () { verOpciones(paqueteDe(zona)); });
    }
  }

  function ofertaElegida(zona) {
    var r = zona.querySelector('input[name="ae_oferta"]:checked');
    if (!r || !datos) {
      return null;
    }
    for (var i = 0; i < datos.ofertas.length; i++) {
      if (datos.ofertas[i].id === r.value) {
        return datos.ofertas[i];
      }
    }
    return null;
  }

  /* ---------------------------------------------------------------- punto de entrega */

  function verPunto(zona) {
    var o = ofertaElegida(zona);
    var caja_p = zona.querySelector('.ae-punto');
    if (!o || o.entrega !== 'punto') {
      caja_p.style.display = 'none';
      caja_p.innerHTML = '';
      return;
    }
    var tr = trDe(o);
    caja_p.style.display = '';
    if (caja_p.getAttribute('data-tr') === tr && caja_p.innerHTML) {
      return;
    }
    caja_p.setAttribute('data-tr', tr);
    var cp = puntoCpComprador || (datos.destino && datos.destino.cp) || '';
    caja_p.innerHTML = '<p><strong>' + esc(T.elige_punto) + '</strong></p><div class="form-inline"><label>' + esc(T.cp_puntos)
      + ' <input type="text" size="8" name="ae_punto_cp" value="' + esc(cp) + '"></label> <button type="button" class="button ae-cargar-puntos">'
      + esc(T.cargar_puntos) + '</button></div><div class="ae-lista-puntos"></div>';
    caja_p.querySelector('.ae-cargar-puntos').addEventListener('click', function () { cargarPuntos(caja_p, tr); });
    cargarPuntos(caja_p, tr);
  }

  function cargarPuntos(caja_p, tr) {
    var lista = caja_p.querySelector('.ae-lista-puntos');
    var cp = caja_p.querySelector('input[name="ae_punto_cp"]').value;
    lista.innerHTML = '<p class="text-muted">' + esc(T.cargando) + '</p>';
    llamar('puntos', { transportista: tr, cp: cp }).then(function (d) {
      if (!d.ok) {
        lista.innerHTML = '<div class="notice notice-error inline"><p>' + esc(d.mensaje) + '</p></div>';
        return;
      }
      if (!d.puntos.length) {
        lista.innerHTML = '<p>' + esc(T.sin_puntos) + '</p>';
        return;
      }
      var h = '';
      var hay = d.puntos.some(function (p) { return p.id === puntoComprador; });
      d.puntos.forEach(function (p, i) {
        var marcado = hay ? p.id === puntoComprador : i === 0;
        h += '<label class="ae-un-punto"><input type="radio" name="ae_punto" value="' + esc(p.id) + '" data-cp="' + esc(p.cp) + '"' + (marcado ? ' checked' : '') + '> '
          + '<strong>' + esc(p.nombre) + '</strong> — ' + esc(p.direccion) + ', ' + esc(p.cp) + ' ' + esc(p.poblacion)
          + (p.km !== null && p.km !== undefined ? ' · ' + esc(String(p.km).replace('.', ',')) + ' ' + esc(T.km) : '')
          + (p.horario ? ' · <small>' + esc(p.horario) + '</small>' : '') + '</label>';
      });
      lista.innerHTML = h;
    }).catch(function (e) {
      lista.innerHTML = '<div class="notice notice-error inline"><p>' + esc(T.error + ' ' + e) + '</p></div>';
    });
  }

  /* ---------------------------------------------------------------- crear, cancelar, actualizar */

  function crear(zona) {
    var o = ofertaElegida(zona);
    if (!o) {
      aviso(T.elige_oferta);
      return;
    }
    var campos = paqueteDe(zona);
    campos.cotizacion = datos.cotizacion;
    campos.oferta = o.id;
    campos.entrega = o.entrega;
    campos.contenido = zona.querySelector('input[name="contenido"]').value;
    if (o.entrega === 'punto') {
      var p = zona.querySelector('input[name="ae_punto"]:checked');
      if (!p) {
        aviso(T.falta_punto);
        return;
      }
      campos.punto = p.value;
      campos.punto_cp = p.getAttribute('data-cp') || '';
      campos.transportista = trDe(o);
    }
    var b = zona.querySelector('.ae-crear');
    b.disabled = true;
    b.textContent = T.creando;
    llamar('crear', campos).then(function (d) {
      if (d.ok) {
        window.location.reload();
        return;
      }
      b.disabled = false;
      b.textContent = T.crear;
      aviso(d.mensaje, 'danger', d.enlace);
    }).catch(function (e) {
      b.disabled = false;
      b.textContent = T.crear;
      aviso(T.error + ' ' + e);
    });
  }

  function accion(nombre, boton) {
    boton.disabled = true;
    llamar(nombre, {}).then(function (d) {
      if (d.ok) {
        window.location.reload();
        return;
      }
      boton.disabled = false;
      aviso(d.mensaje);
    }).catch(function (e) {
      boton.disabled = false;
      aviso(T.error + ' ' + e);
    });
  }

  var ver = caja.querySelector('.ae-ver-opciones');
  if (ver) {
    ver.addEventListener('click', function () { verOpciones(); });
  }
  var cancelar = caja.querySelector('.ae-cancelar');
  if (cancelar) {
    cancelar.addEventListener('click', function () {
      if (window.confirm(T.confirmar_cancelar)) {
        accion('cancelar', cancelar);
      }
    });
  }
  var actualizar = caja.querySelector('.ae-actualizar');
  if (actualizar) {
    actualizar.addEventListener('click', function () { accion('actualizar', actualizar); });
  }
  var quitar = caja.querySelector('.ae-quitar-aviso');
  if (quitar) {
    quitar.addEventListener('click', function () { accion('quitar_aviso', quitar); });
  }
})();
