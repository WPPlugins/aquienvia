/**
 * AquiEnvia en el pago de bloques de WooCommerce: debajo de los métodos de envío (hueco
 * ExperimentalOrderShippingPackages), si el método elegido es de entrega en punto, un contenedor donde puntos.js pinta
 * la lista y el mapa. React solo pinta el contenedor vacío; lo de dentro lo pone puntos.js, así React no lo toca.
 * Sin construir: usa los globales wp.* y wc.blocksCheckout que ya carga el pago de bloques.
 */
(function () {
  'use strict';
  var wp = window.wp;
  var wc = window.wc;
  if (!wp || !wp.plugins || !wp.element || !wp.data || !wc || !wc.blocksCheckout || !wc.blocksCheckout.ExperimentalOrderShippingPackages) {
    return;
  }
  var el = wp.element.createElement;
  var Hueco = wc.blocksCheckout.ExperimentalOrderShippingPackages;

  function transportistaElegido(paquetes) {
    var tr = '';
    (paquetes || []).forEach(function (p) {
      (p.shipping_rates || []).forEach(function (r) {
        var m = /^aquienvia_(correos|gls|ups)(:|$)/.exec(r.rate_id || r.method_id || '');
        if (r.selected && m) {
          tr = m[1];
        }
      });
    });
    return tr;
  }

  function Selector() {
    var datos = wp.data.useSelect(function (select) {
      var cart = select('wc/store/cart');
      return {
        tr: transportistaElegido(cart.getShippingRates()),
        cp: (cart.getCustomerData().shippingAddress || {}).postcode || ''
      };
    }, []);
    var ref = wp.element.useRef(null);
    wp.element.useEffect(function () {
      if (ref.current && datos.tr && window.AquienviaPuntos) {
        ref.current.setAttribute('data-transportista', datos.tr);
        // Con otro código postal se vuelven a pedir los puntos
        window.AquienviaPuntos.montar(ref.current, ref.current.getAttribute('data-cp') !== datos.cp);
        ref.current.setAttribute('data-cp', datos.cp);
      }
    }, [datos.tr, datos.cp]);
    if (!datos.tr) {
      return null;
    }
    return el('div', { className: 'aquienvia-puntos aquienvia-puntos-bloques', ref: ref });
  }

  wp.plugins.registerPlugin('aquienvia-puntos', {
    scope: 'woocommerce-checkout',
    render: function () {
      return el(Hueco, null, el(Selector));
    }
  });
})();
