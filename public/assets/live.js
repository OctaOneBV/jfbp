// Live-kaarten in het beheer: overzicht (alle vestigingen), één vestiging, één fiets.
// Gegevens staan als JSON in <script type="application/json" id="vlootdata"> (geen inline JavaScript, CSP).
document.addEventListener('DOMContentLoaded', function () {
  var popupOpen = false;

  // Elke 30 seconden verversen, behalve als iemand iets aan het invullen is of een popup open heeft.
  var bezig = false;
  document.addEventListener('input', function () { bezig = true; });
  setInterval(function () {
    var actief = document.activeElement;
    if (bezig || popupOpen || (actief && /^(INPUT|TEXTAREA|SELECT)$/.test(actief.tagName))) return;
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
  kaart.on('popupopen', function () { popupOpen = true; });
  kaart.on('popupclose', function () { popupOpen = false; });
  kaart.once('click', function () { kaart.scrollWheelZoom.enable(); });

  // groen = vrij, blauw = verhuurd, geel = huurder te vroeg/te laat, rood = mogelijke diefstal, oranje = reparatie
  var kleur = {
    alarm: '#b3261e', geel: '#f6c343', vrij: '#1d7a46', verhuurd: '#0a7fb0', transport: '#6b4fa0',
    onderhoud: '#c25e00', geen_tracker: '#767676', letop: '#767676'
  };
  function fietskleur(f) { return f.status === 'alarm' && f.kleur === 'geel' ? kleur.geel : (kleur[f.status] || '#767676'); }

  function el_(tag, cls, t) {
    var e = document.createElement(tag);
    if (cls) e.className = cls;
    if (t != null) e.textContent = t;
    return e;
  }
  function tekst(t) { return el_('span', null, t); }

  // Klein fietssymbool (SVG via DOM, dus geen inline code nodig).
  function fietsIcoon(kleurCode) {
    var ns = 'http://www.w3.org/2000/svg';
    var svg = document.createElementNS(ns, 'svg');
    svg.setAttribute('viewBox', '0 0 24 24');
    svg.setAttribute('width', '28');
    svg.setAttribute('height', '28');
    svg.setAttribute('aria-hidden', 'true');
    svg.setAttribute('class', 'popup-fiets');
    [['circle', { cx: 5.5, cy: 16.5, r: 3.5 }], ['circle', { cx: 18.5, cy: 16.5, r: 3.5 }],
     ['path', { d: 'M5.5 16.5 9.5 8h6l3 8.5M9.5 8l3 8.5h-7M12 5.5h3M15.5 8l-1-2.5' }]].forEach(function (d) {
      var n = document.createElementNS(ns, d[0]);
      Object.keys(d[1]).forEach(function (k) { n.setAttribute(k, d[1][k]); });
      n.setAttribute('fill', 'none');
      n.setAttribute('stroke', kleurCode);
      n.setAttribute('stroke-width', '1.8');
      n.setAttribute('stroke-linecap', 'round');
      n.setAttribute('stroke-linejoin', 'round');
      svg.appendChild(n);
    });
    return svg;
  }
  function regel(doel, label, waarde) {
    if (waarde == null || waarde === '') return;
    var r = el_('div', 'popup-regel');
    r.appendChild(el_('span', 'popup-label', label));
    r.appendChild(el_('span', null, String(waarde)));
    doel.appendChild(r);
  }
  function popup(f) {
    var k = fietskleur(f);
    var box = el_('div', 'fiets-popup');
    var kop = el_('div', 'popup-kop');
    kop.appendChild(fietsIcoon(k));
    var titel = el_('div');
    titel.appendChild(el_('strong', null, 'Fiets ' + f.nummer));
    var status = el_('div', 'popup-status', f.tekst);
    status.style.color = k === kleur.geel ? '#7a4a00' : k;
    titel.appendChild(status);
    kop.appendChild(titel);
    box.appendChild(kop);
    regel(box, 'Maat', f.maat);
    regel(box, 'Positie', f.gezien);
    regel(box, 'Afstand', f.afstand);
    regel(box, 'Batterij', f.batterij != null ? f.batterij + '%' : null);
    if (data.modus !== 'fiets') {
      var a = el_('a', 'popup-link', 'Details, huurders en route');
      a.href = '/beheer/fiets.php?id=' + encodeURIComponent(f.id);
      box.appendChild(a);
    }
    return box;
  }

  var punten = [];

  // Vestigingen.
  data.vestigingen.forEach(function (v) {
    punten.push([v.lat, v.lon]);
    if (data.modus === 'overzicht') {
      // Eén stip per vestiging; rood bij alarm. Klikken = inzoomen op de vestiging.
      var c = v.rood ? kleur.alarm : (v.alarm ? kleur.geel : (v.stil ? kleur.letop : kleur.vrij));
      var m = L.circleMarker([v.lat, v.lon], {
        radius: v.alarm ? 13 : 10, color: '#ffffff', weight: 2, fillColor: c, fillOpacity: 0.95
      }).addTo(kaart);
      var tip = v.naam + ': ' + (v.alarm ? v.alarm + ' alarm' : (v.stil ? v.stil + ' zonder signaal' : 'in orde'))
        + ' · ' + v.vrij + ' vrij van ' + v.totaal;
      m.bindTooltip(tekst(tip));
      m.on('click', function () { window.location.href = '/beheer/live.php?v=' + encodeURIComponent(v.id); });
    } else {
      L.circle([v.lat, v.lon], { radius: v.straal, color: '#11357a', weight: 1.5, dashArray: '4 4', fillOpacity: 0.05 })
        .addTo(kaart).bindTooltip(tekst(v.naam + ' (straal ' + v.straal + ' m)'));
    }
  });

  // Spoor van één fiets.
  if (data.spoor && data.spoor.length > 1) {
    L.polyline(data.spoor, { color: kleur.alarm, weight: 3, opacity: 0.75 }).addTo(kaart);
    data.spoor.forEach(function (p) { punten.push(p); });
  }

  // Fietsen (alarmen bovenop).
  data.fietsen.sort(function (a, b) { return (a.status === 'alarm') - (b.status === 'alarm'); });
  data.fietsen.forEach(function (f) {
    var m = L.circleMarker([f.lat, f.lon], {
      radius: f.status === 'alarm' ? 9 : 7, color: '#ffffff', weight: 2,
      fillColor: fietskleur(f), fillOpacity: 1
    }).addTo(kaart)
      .bindTooltip(tekst(f.nummer + ': ' + f.tekst), { permanent: data.modus === 'fiets' })
      .bindPopup(popup(f), { minWidth: 200, maxWidth: 260 });
    punten.push([f.lat, f.lon]);
  });

  if (punten.length) {
    kaart.fitBounds(punten, { padding: [30, 30], maxZoom: data.modus === 'overzicht' ? 12 : 17 });
  } else {
    kaart.setView([52.1, 5.3], 7); // Nederland
  }
});
