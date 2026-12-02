// Live-overzicht: kaart met de fietsen en automatisch verversen.
// Gegevens staan als JSON in <script type="application/json" id="vlootdata"> (geen inline JavaScript, CSP).
document.addEventListener('DOMContentLoaded', function () {
  // Elke 30 seconden verversen, behalve als iemand iets aan het invullen is.
  var bezig = false;
  document.addEventListener('input', function () { bezig = true; });
  setInterval(function () {
    var actief = document.activeElement;
    if (bezig || (actief && /^(INPUT|TEXTAREA|SELECT)$/.test(actief.tagName))) return;
    window.location.reload();
  }, 30000);

  var el = document.getElementById('vloot-kaart');
  var bron = document.getElementById('vlootdata');
  if (!el || !bron || typeof L === 'undefined') return;
  var data;
  try { data = JSON.parse(bron.textContent); } catch (e) { return; }

  var kaart = L.map(el, { scrollWheelZoom: false });
  L.tileLayer(el.dataset.tegels, {
    maxZoom: 19,
    attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>-bijdragers'
  }).addTo(kaart);

  var kleur = {
    alarm: '#b3261e', vrij: '#1d7a46', verhuurd: '#00afef', transport: '#6b4fa0',
    onderhoud: '#888888', geen_tracker: '#888888'
  };
  function tekst(t) { var s = document.createElement('span'); s.textContent = t; return s; }

  var punten = [];
  data.vestigingen.forEach(function (v) {
    L.circle([v.lat, v.lon], { radius: v.straal, color: '#11357a', weight: 1.5, dashArray: '4 4', fillOpacity: 0.05 })
      .addTo(kaart).bindTooltip(tekst(v.naam + ' (straal ' + v.straal + ' m)'));
    punten.push([v.lat, v.lon]);
  });
  // Alarmen bovenop tekenen.
  data.fietsen.sort(function (a, b) { return (a.status === 'alarm') - (b.status === 'alarm'); });
  data.fietsen.forEach(function (f) {
    L.circleMarker([f.lat, f.lon], {
      radius: f.status === 'alarm' ? 9 : 7, color: '#ffffff', weight: 2,
      fillColor: kleur[f.status] || '#888888', fillOpacity: 1
    }).addTo(kaart).bindTooltip(tekst(f.nummer + ': ' + f.tekst));
    punten.push([f.lat, f.lon]);
  });

  if (punten.length) {
    kaart.fitBounds(punten, { padding: [30, 30], maxZoom: 16 });
  } else {
    kaart.setView([52.1, 5.3], 7); // Nederland
  }
  kaart.once('click', function () { kaart.scrollWheelZoom.enable(); });
});
