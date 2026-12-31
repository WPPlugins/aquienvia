/**
 * AquiEnvia > Ajustes: añadir y quitar reglas, y enseñar el desplegable de servicio solo con «Este servicio».
 */
(function () {
  'use strict';
  var tabla = document.querySelector('#ae_reglas tbody');
  var mas = document.getElementById('ae_regla_mas');
  var plantilla = document.getElementById('ae_regla_nueva');
  if (!tabla || !mas || !plantilla) {
    return;
  }
  function enlazar(fila) {
    var crit = fila.querySelector('select[name="regla_criterio[]"]');
    var serv = fila.querySelector('select[name="regla_servicio[]"]');
    fila.querySelector('.ae-regla-quitar').addEventListener('click', function () { fila.parentNode.removeChild(fila); });
    function ver() { serv.style.display = crit.value === 'servicio' ? '' : 'none'; }
    crit.addEventListener('change', ver);
    ver();
  }
  Array.prototype.forEach.call(tabla.querySelectorAll('tr'), enlazar);
  mas.addEventListener('click', function () {
    var tmp = document.createElement('tbody');
    tmp.innerHTML = plantilla.innerHTML;
    var fila = tmp.querySelector('tr');
    tabla.appendChild(fila);
    enlazar(fila);
  });
})();
