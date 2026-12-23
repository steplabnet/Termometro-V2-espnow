<!DOCTYPE html>
<html lang="it" data-theme="light">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#f8f9ff">
<meta name="description" content="Temperatura, umidità, pressione, fiume Piave e previsioni a Cesana.">
<title>Stazione meteo Cesana</title>
<link rel="manifest" href="meteo.webmanifest">
<link rel="icon" type="image/png" sizes="192x192" href="meteo-icona-192.png">
<link rel="apple-touch-icon" href="meteo-icona-180.png">
<script>
/* Prima del disegno: applica il tema salvato, così la pagina non lampeggia. */
(function () {
  var mq = window.matchMedia('(prefers-color-scheme: dark)');
  function leggi(k) { try { return localStorage.getItem(k); } catch (e) { return null; } }
  window.applicaTema = function () {
    var t = leggi('energia-tema');
    var scuro = t === 'dark' || (t !== 'light' && mq.matches);
    document.documentElement.setAttribute('data-theme', scuro ? 'dark' : 'light');
    document.querySelector('meta[name="theme-color"]').content = scuro ? '#111418' : '#f8f9ff';
  };
  window.applicaTema();
  if (leggi('energia-animazioni') === 'no') document.documentElement.classList.add('ferme');
  if (mq.addEventListener) mq.addEventListener('change', window.applicaTema);
})();
</script>
<style>
:root {
  color-scheme: light;
  --primary: #36618e; --on-primary: #ffffff;
  --primary-c: #d1e4ff; --on-primary-c: #001d36;
  --secondary-c: #d7e3f7; --on-secondary-c: #101c2b;
  --bg: #f8f9ff; --card: #ffffff;
  --sup: #eceef4; --sup-alta: #e6e8ee; --sup-altissima: #e1e2e8;
  --testo: #191c20; --testo-2: #43474e;
  --bordo: #73777f; --bordo-tenue: #c3c7cf; --linea: #e6e8ee;
  --errore: #ba1a1a; --errore-c: #ffdad6; --on-errore-c: #410002;
  --sole: #c77700; --sole-bg: #ffe3bf;
  --batt: #0b8f6a; --batt-bg: #c5f0de;
  --rete: #2a78d6; --rete-bg: #d6e6fb;
  --nav: 80px; --sotto: env(safe-area-inset-bottom, 0px); --sopra: env(safe-area-inset-top, 0px);
}
:root[data-theme="dark"] {
  color-scheme: dark;
  --primary: #a0cafd; --on-primary: #003258;
  --primary-c: #194975; --on-primary-c: #d1e4ff;
  --secondary-c: #3b4858; --on-secondary-c: #d7e3f7;
  --bg: #111418; --card: #1a1d21;
  --sup: #1d2024; --sup-alta: #272a2f; --sup-altissima: #32353a;
  --testo: #e1e2e8; --testo-2: #c3c7cf;
  --bordo: #8d9199; --bordo-tenue: #43474e; --linea: #2c2f34;
  --errore: #ffb4ab; --errore-c: #93000a; --on-errore-c: #ffdad6;
  --sole: #c98500; --sole-bg: #452c00;
  --batt: #199e70; --batt-bg: #003d2a;
  --rete: #3987e5; --rete-bg: #0d335f;
}
*, *::before, *::after { box-sizing: border-box; }
[hidden] { display: none !important; }
html { -webkit-text-size-adjust: 100%; }
body {
  margin: 0; background: var(--bg); color: var(--testo);
  font: 400 14px/20px Roboto, "Google Sans", system-ui, -apple-system, "Segoe UI", sans-serif;
  font-variant-numeric: tabular-nums;
  padding: calc(64px + var(--sopra)) env(safe-area-inset-right, 0px) calc(var(--nav) + 16px + var(--sotto)) env(safe-area-inset-left, 0px);
}
h1, h2, p, dl, dd { margin: 0; padding: 0; }
svg { display: block; }
.ico { width: 24px; height: 24px; fill: currentColor; flex: none; }
button, input { font: inherit; color: inherit; }
button { cursor: pointer; }
:focus-visible { outline: 3px solid var(--primary); outline-offset: 2px; }
.sr { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); white-space: nowrap; }

/* Intestazione */
.testata {
  position: fixed; z-index: 5; top: 0; left: 0; right: 0; height: calc(64px + var(--sopra));
  padding: var(--sopra) 16px 0; background: var(--bg);
  display: flex; align-items: center; justify-content: space-between; gap: 12px;
}
h1 { font-size: 22px; line-height: 28px; font-weight: 400; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.stato {
  display: inline-flex; align-items: center; gap: 6px; height: 32px; padding: 0 12px 0 8px; flex: none;
  border: 1px solid var(--bordo-tenue); border-radius: 8px; color: var(--testo-2); font-weight: 500; white-space: nowrap;
}
.stato .ico { width: 18px; height: 18px; color: var(--primary); }
.stato.guasto { border-color: var(--errore); }
.stato.guasto .ico { color: var(--errore); }

/* Navigazione */
.nav {
  position: fixed; z-index: 6; left: 0; right: 0; bottom: 0; height: calc(var(--nav) + var(--sotto));
  padding: 12px env(safe-area-inset-right, 0px) var(--sotto) env(safe-area-inset-left, 0px);
  background: var(--sup); display: flex; justify-content: space-around; align-items: flex-start;
}
.nav a {
  flex: 1; min-width: 0; display: flex; flex-direction: column; align-items: center; gap: 4px;
  color: var(--testo-2); text-decoration: none; font-size: 12px; line-height: 16px; font-weight: 500; border-radius: 16px;
}
.nav .pillola { width: 64px; height: 32px; border-radius: 16px; display: grid; place-items: center; }
.nav a:hover .pillola { background: var(--sup-altissima); }
.nav a[aria-current] { color: var(--testo); }
.nav a[aria-current] .pillola { background: var(--secondary-c); color: var(--on-secondary-c); }

/* Griglia e card */
main { max-width: 1120px; margin: 0 auto; padding: 0 16px; }
.griglia { display: grid; grid-template-columns: minmax(0, 1fr); gap: 12px; }
#avvisi:not(:empty) { margin-bottom: 12px; display: grid; gap: 12px; }
.card { background: var(--card); border-radius: 20px; padding: 16px; min-width: 0; }
h2 { font-size: 16px; line-height: 24px; font-weight: 500; }
.sub { color: var(--testo-2); }
/* Tocco sui dati: il pulsante copre tutta la scheda e porta al grafico */
.card { scroll-margin-top: calc(72px + var(--sopra)); }
.card.tocca { position: relative; }
.apri { position: absolute; inset: 0; z-index: 1; border: 0; border-radius: inherit; background: none; color: inherit; padding: 16px 12px; display: flex; justify-content: flex-end; align-items: flex-start; }
.apri .ico { color: var(--testo-2); }
.eroe .apri .ico { color: inherit; }
button.riq { border: 0; color: inherit; text-align: left; position: relative; }
button.riq .ico { position: absolute; top: 8px; right: 4px; width: 20px; height: 20px; color: var(--testo-2); }
.apri:active { background: color-mix(in srgb, currentColor 8%, transparent); }
button.riq:active { background: var(--sup-alta); }
@media (hover: hover) { .apri:hover { background: color-mix(in srgb, currentColor 5%, transparent); } button.riq:hover { background: var(--sup-alta); } }
.card > h2 { margin-bottom: 12px; }
.card > h2.con-sub { margin-bottom: 0; }
.card > h2.con-sub + .sub { margin-bottom: 12px; }

/* Card principale */
.card.eroe { background: var(--primary-c); color: var(--on-primary-c); border-radius: 28px; padding: 20px; display: flex; flex-direction: column; }
.card.eroe > h2 { margin: 0; }
.grande { font-size: 52px; line-height: 60px; font-weight: 400; margin: 4px 0; }
.grande span { font-size: 22px; line-height: 28px; margin-left: 6px; }
.fr { margin-right: 2px; }
.fr .ico { width: 16px; height: 16px; }
.fr.giu .ico { transform: rotate(180deg); }
.card.eroe .grande { display: flex; flex-wrap: wrap; align-items: baseline; }
/* Riquadro della variazione: il bordo alto è a filo con la cima delle cifre (52px × .71 sopra la linea di base) */
.grande small { position: relative; top: -20px; height: 24px; margin-left: 10px; padding: 0 8px; border-radius: 8px; background: color-mix(in srgb, currentColor 12%, transparent); display: inline-flex; align-items: center; white-space: nowrap; }
.grande small:empty { display: none; }
.grande small b { align-self: baseline; font-size: 14px; line-height: 24px; font-weight: 500; }
.eroe .altri { display: flex; flex-direction: column; align-items: flex-start; gap: 0 20px; margin-bottom: 8px; }
.eroe .altri b { font-size: 16px; line-height: 24px; font-weight: 500; white-space: nowrap; }
.eroe .spiega { min-height: 20px; padding-right: 136px; }
.scena { width: 100%; max-width: 460px; margin: auto auto 0; padding-top: 12px; }
.scena svg { width: 100%; height: auto; }

/* Scena meteo */
.sc-terra { stroke: var(--on-primary-c); stroke-width: 2; stroke-linecap: round; opacity: .35; }
.sc-monte-a { fill: var(--primary); opacity: .3; }
.sc-monte-b { fill: var(--primary); opacity: .5; }
.sc-neve-cima { fill: #ffffff; opacity: .85; }
.sc-tetto { fill: var(--primary); }
.sc-muro { fill: var(--card); }
.sc-porta { fill: var(--primary); opacity: .55; }
.sc-finestra { fill: #ffd257; animation: pulsa 4s ease-in-out infinite; }
.sc-tronco { stroke: var(--on-primary-c); stroke-width: 4; stroke-linecap: round; opacity: .6; }
.sc-chioma { fill: var(--batt); }
.sc-albero { transform-box: fill-box; transform-origin: bottom; }
.sc-albero.vento { animation: piega 2.4s ease-in-out infinite; }
.sc-tubo { fill: var(--card); stroke: var(--on-primary-c); stroke-width: 2.4; }
.sc-merc { fill: var(--rete); }
.sc-col { transform-box: fill-box; transform-origin: bottom; transition: transform .8s ease; }
.sc-tacca { stroke: var(--on-primary-c); stroke-width: 2; stroke-linecap: round; opacity: .6; }
.portata { text-align: center; line-height: 24px; }
.portata b { font-size: 16px; font-weight: 500; }
.portata .sub { display: block; font-size: 12px; line-height: 16px; }
.avviso .av-grafico { align-self: center; flex: none; color: inherit; background: color-mix(in srgb, currentColor 16%, transparent); }
.avviso .av-grafico { margin-left: auto; }
.avviso .av-grafico:hover { background: color-mix(in srgb, currentColor 26%, transparent); }
.fr-grande + .av-grafico { margin-left: 4px; }
.fr-grande { margin-left: auto; align-self: center; flex: none; }
.fr-grande .ico { width: 48px; height: 48px; }
.fr-grande.giu .ico { transform: rotate(180deg); }
.fr-grande.pari .ico { transform: rotate(90deg); }
.portata .fr, #p-dati .fr, .avviso .fr { display: inline-block; vertical-align: -3px; }
.termo { position: absolute; right: 20px; bottom: 104px; height: 50%; width: auto; }
.sc-mm { fill: var(--on-primary-c); font-size: 14px; }
.sc-mm .v { font-size: 17px; font-weight: 500; }
.sc-fiume { fill: none; stroke: var(--primary); stroke-width: 10; stroke-linecap: round; opacity: .35; }
.k-prim { stroke: var(--primary); }
.sc-fiume.via { opacity: .12; }
.cielo > g { opacity: 0; transition: opacity .6s; }
.cielo[data-c~="sole"] .c-sole, .cielo[data-c~="nuvola"] .c-nuvola, .cielo[data-c~="nuvole"] .c-nuvole, .cielo[data-c~="notte"] .c-notte,
.cielo[data-c~="pioggia"] .c-pioggia, .cielo[data-c~="neve"] .c-neve, .cielo[data-c~="nebbia"] .c-nebbia, .cielo[data-c~="lampo"] .c-lampo { opacity: 1; }
.c-raggi { transform-box: fill-box; transform-origin: center; animation: gira 24s linear infinite; }
.c-nube { fill: #b9c3d0; animation: oscilla 7s ease-in-out infinite; }
.c-nube.due { fill: #a3afbf; animation-duration: 9s; animation-direction: reverse; }
.c-stella { animation: pulsa 3s ease-in-out infinite; }
.c-stella:nth-of-type(2n) { animation-delay: -1.1s; }
.c-stella:nth-of-type(3n) { animation-delay: -2s; }
.c-goccia { stroke: var(--rete); stroke-width: 3; stroke-linecap: round; stroke-dasharray: 8 20; fill: none; animation: cade .7s linear infinite; }
.c-fiocco { stroke: #ffffff; stroke-width: 5; stroke-linecap: round; stroke-dasharray: 0 28; fill: none; animation: cade 3s linear infinite; }
:root[data-theme="light"] .c-fiocco { stroke: #7d9cc0; }
.c-banco { stroke: #b9c3d0; stroke-width: 7; stroke-linecap: round; opacity: .8; animation: oscilla 9s ease-in-out infinite; }
.c-saetta { fill: #ffc53d; animation: lampo 3.5s linear infinite; }
@keyframes cade { from { stroke-dashoffset: 28; } to { stroke-dashoffset: 0; } }
@keyframes piega { 0%, 100% { transform: rotate(-3deg); } 50% { transform: rotate(5deg); } }
@keyframes lampo { 0%, 60%, 70% { opacity: 1; } 65% { opacity: .2; } 85% { opacity: .5; } }
.punti { fill: none; stroke-width: 5; stroke-linecap: round; stroke-dasharray: 1 13; opacity: 0; animation: scorri 1s linear infinite; }
.punti.on { opacity: 1; }
@keyframes scorri { from { stroke-dashoffset: 14; } to { stroke-dashoffset: 0; } }
@keyframes gira { to { transform: rotate(360deg); } }
@keyframes pulsa { 50% { opacity: .45; } }
@keyframes oscilla { 0%, 100% { transform: translateX(-4px); } 50% { transform: translateX(6px); } }

/* Temperature */
.temp { display: grid; }
.temp .voce { min-height: 72px; border-bottom: 1px solid var(--linea); }
.temp .voce:last-child { border-bottom: 0; }
.temp .voce .sub { display: block; font-size: 12px; line-height: 16px; }
.temp .voce b { font-size: 20px; line-height: 28px; white-space: nowrap; }
.tondo.neutro { background: var(--secondary-c); color: var(--on-secondary-c); }

/* Prossimi giorni */
.giorno { display: grid; grid-template-columns: 40px minmax(0, 1fr) auto auto; align-items: center; gap: 12px; min-height: 64px; border-bottom: 1px solid var(--linea); }
.giorno:last-child { border-bottom: 0; }
.giorno .nome b { display: block; font-weight: 500; }
.giorno .nome b::first-letter { text-transform: uppercase; }
.giorno .acqua { color: var(--testo-2); display: flex; align-items: center; gap: 2px; min-width: 52px; justify-content: flex-end; }
.giorno .acqua .ico { width: 16px; height: 16px; }
.giorno .tt { min-width: 72px; text-align: right; white-space: nowrap; }
.giorno .tt b { font-size: 16px; line-height: 24px; font-weight: 500; }
.nota a { color: var(--primary); }
@media (max-width: 359px) { .giorno { gap: 8px; } .giorno .tt { min-width: 62px; } .giorno .acqua { min-width: 46px; } }

/* Cinque giorni da toccare, con il dettaglio sotto */
.cinque { display: grid; grid-template-columns: repeat(5, minmax(0, 1fr)); gap: 4px; }
.cinque button { border: 0; border-radius: 12px; background: none; padding: 8px 2px; min-width: 0; display: flex; flex-direction: column; align-items: center; gap: 2px; }
.cinque button:active, .cinque button[aria-expanded="true"] { background: var(--secondary-c); color: var(--on-secondary-c); }
@media (hover: hover) { .cinque button:not([aria-expanded="true"]):hover { background: var(--sup-alta); } }
.cinque .g { font-weight: 500; }
.cinque .g::first-letter { text-transform: uppercase; }
.cinque .ico { width: 32px; height: 32px; margin: 4px 0; color: var(--testo-2); }
.cinque .ico.sole { color: var(--sole); }
.cinque .ico.acqua { color: var(--rete); }
.cinque b { font-size: 16px; line-height: 24px; font-weight: 500; }
.cinque .m, .cinque .p { font-size: 12px; line-height: 16px; min-height: 16px; }
.cinque button:not([aria-expanded="true"]) .m, .cinque button:not([aria-expanded="true"]) .p { color: var(--testo-2); }
#gg { margin-top: 12px; padding-top: 16px; border-top: 1px solid var(--linea); }
#gg h3 { margin: 0; font-size: 14px; line-height: 20px; font-weight: 500; }
#gg .testa { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin-bottom: 8px; }
#gg .testa h3 { font-size: 16px; line-height: 24px; }
#gg .testa h3::first-letter { text-transform: uppercase; }
.gg-grafici { display: grid; grid-template-columns: minmax(0, 1fr); gap: 20px; margin-top: 20px; }
.gg-grafici h3 { margin-bottom: 8px !important; }
.grafico.basso, .grafico.basso svg, .vuoto.basso { height: 160px; }

/* Righe con icona */
.voce { display: flex; align-items: center; gap: 12px; min-height: 56px; }
.tondo { width: 40px; height: 40px; border-radius: 50%; display: grid; place-items: center; flex: none; }
.tondo.sole { background: var(--sole-bg); color: var(--sole); }
.tondo.batt { background: var(--batt-bg); color: var(--batt); }
.tondo.rete { background: var(--rete-bg); color: var(--rete); }
.voce .nome { flex: 1; min-width: 0; }
.voce b { font-size: 16px; line-height: 24px; font-weight: 500; }

/* Riquadri */
.riquadri { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 8px; }
.riq { background: var(--sup); border-radius: 12px; padding: 12px; min-width: 0; }
.riq span { display: block; }
.riq .e { font-size: 12px; line-height: 16px; color: var(--testo-2); }
.riq .v { font-size: 20px; line-height: 28px; font-weight: 500; margin-top: 2px; }
.riq .n { font-size: 12px; line-height: 16px; color: var(--testo-2); }

/* Elenchi */
.elenco > div { display: flex; justify-content: space-between; gap: 16px; padding: 12px 0; border-bottom: 1px solid var(--linea); }
.elenco > div:last-child { border-bottom: 0; padding-bottom: 0; }
.elenco dt { color: var(--testo-2); min-width: 0; }
.elenco dd { font-weight: 500; text-align: right; flex: none; max-width: 60%; }
.elenco a { color: var(--primary); }

/* Anello */
.anello-box { display: flex; align-items: center; gap: 20px; flex-wrap: wrap; }
.anello { position: relative; width: 148px; height: 148px; flex: none; }
.anello circle { fill: none; stroke-width: 12; }
.anello .fondo { stroke: var(--sup-altissima); }
.anello .arco { stroke: var(--batt); stroke-linecap: round; transform: rotate(-90deg); transform-origin: 74px 74px; transition: stroke-dashoffset .8s ease; }
.anello .num { position: absolute; inset: 0; display: grid; place-items: center; font-size: 28px; line-height: 36px; }
.anello-box .testo { flex: 1 1 130px; min-width: 0; }
.anello-box .testo b { display: block; font-size: 20px; line-height: 28px; font-weight: 500; }

/* Collegamento alla stazione meteo, in fondo a ogni sezione */
.meteo { display: flex; align-items: center; gap: 12px; margin-top: 12px; color: var(--testo); text-decoration: none; }
.meteo:hover { background: var(--sup-alta); }
.meteo .tondo { background: var(--secondary-c); color: var(--on-secondary-c); }
.meteo .nome { flex: 1; min-width: 0; }
.meteo b { display: block; font-size: 16px; line-height: 24px; font-weight: 500; }
.meteo > .ico { color: var(--testo-2); }

/* Comandi */
.tondino { width: 48px; height: 48px; border: 0; border-radius: 24px; background: none; color: var(--testo-2); display: grid; place-items: center; flex: none; }
.tondino:hover:not(:disabled) { background: var(--sup-alta); }
.tondino:disabled { opacity: .35; cursor: default; }
.segmenti { display: flex; height: 40px; border: 1px solid var(--bordo); border-radius: 20px; overflow: hidden; }
.segmenti button { flex: 1 1 auto; min-width: 0; border: 0; border-left: 1px solid var(--bordo); background: none; padding: 0 8px; font-weight: 500; display: flex; align-items: center; justify-content: center; gap: 6px; }
.segmenti button:first-child { border-left: 0; }
.segmenti button[aria-pressed="true"] { background: var(--secondary-c); color: var(--on-secondary-c); }
.segmenti button:focus-visible { outline-offset: -4px; border-radius: 20px; }
.segmenti .ico { width: 18px; height: 18px; display: none; }
.segmenti button[aria-pressed="true"] .ico { display: block; }
.riga-int { display: flex; align-items: center; justify-content: space-between; gap: 16px; min-height: 56px; margin-top: 12px; }
.interr { position: relative; width: 52px; height: 32px; border-radius: 16px; border: 2px solid var(--bordo); background: var(--sup-altissima); padding: 0; flex: none; }
.interr::after { content: ""; position: absolute; top: 6px; left: 6px; width: 16px; height: 16px; border-radius: 50%; background: var(--bordo); transition: transform .15s, background .15s; }
.interr::before { content: ""; position: absolute; inset: -10px 0; }
.interr[aria-checked="true"] { background: var(--primary); border-color: var(--primary); }
.interr[aria-checked="true"]::after { background: var(--on-primary); transform: translateX(20px) scale(1.5); }

/* Avvisi */
.avviso { display: flex; gap: 12px; border-radius: 16px; padding: 16px; background: var(--sup-alta); }
.avviso.guasto { background: var(--errore-c); color: var(--on-errore-c); }
.avviso b { display: block; font-size: 16px; line-height: 24px; font-weight: 500; }

/* Sezioni richiudibili */
details > summary { display: flex; align-items: center; justify-content: space-between; gap: 12px; min-height: 48px; cursor: pointer; list-style: none; font-weight: 500; border-radius: 8px; }
details > summary::-webkit-details-marker { display: none; }
details > summary .ico { color: var(--testo-2); transition: transform .15s; }
details[open] > summary .ico { transform: rotate(180deg); }
details.card { padding-top: 4px; padding-bottom: 4px; }
details.card[open] { padding-bottom: 16px; }
details.card > summary { font-size: 16px; line-height: 24px; }

/* Periodo */
.periodo { display: grid; gap: 4px; }
.giorni { display: flex; align-items: center; justify-content: space-between; min-height: 48px; }
.giorni .etich { flex: 1; text-align: center; font-size: 16px; line-height: 24px; font-weight: 500; }
.giorni .etich::first-letter { text-transform: uppercase; }

/* Grafici */
.legenda { display: flex; flex-wrap: wrap; gap: 4px 16px; margin-bottom: 8px; font-size: 12px; line-height: 16px; color: var(--testo-2); }
.legenda span { display: inline-flex; align-items: center; gap: 6px; }
.legenda i { width: 12px; height: 12px; border-radius: 3px; }
.legenda i.tratto { height: 3px; width: 16px; border-radius: 2px; }
.grafico { position: relative; height: 220px; touch-action: pan-y; border-radius: 8px; }
.grafico svg { width: 100%; height: 220px; }
.grafico text { font-size: 11px; fill: var(--testo-2); }
.g-linea { stroke: var(--linea); stroke-width: 1; }
.g-mirino { stroke: var(--bordo); stroke-width: 1; }
.grafico text.g-segno { fill: var(--testo); font-weight: 600; paint-order: stroke; stroke: var(--card); stroke-width: 3px; }
.vuoto { height: 220px; display: grid; place-items: center; text-align: center; color: var(--testo-2); padding: 0 24px; }
.fumetto { position: absolute; z-index: 2; top: 0; pointer-events: none; background: var(--sup-altissima); border-radius: 12px; padding: 8px 12px; font-size: 12px; line-height: 18px; min-width: 132px; }
.fumetto b { font-weight: 500; }
.fumetto div { display: flex; align-items: center; gap: 6px; white-space: nowrap; }
.fumetto i { width: 8px; height: 8px; border-radius: 50%; flex: none; }
.fumetto span:last-child { margin-left: auto; padding-left: 8px; font-weight: 500; }
table { width: 100%; border-collapse: collapse; font-size: 12px; line-height: 16px; }
th, td { padding: 8px 2px; text-align: right; border-bottom: 1px solid var(--linea); font-weight: 400; }
thead th { color: var(--testo-2); font-weight: 500; }
th:first-child { text-align: left; }
.nota { font-size: 12px; line-height: 16px; color: var(--testo-2); }
.card .nota { padding-top: 12px; }
.carico { opacity: .5; transition: opacity .2s .25s; }

@media (max-width: 599px) { h1 { font-size: 20px; line-height: 24px; white-space: normal; } }
@media (max-width: 359px) {
  .stato { padding: 0 8px 0 6px; font-size: 12px; }
  h1 { font-size: 18px; }
  .termo { right: 10px; }
  .segmenti button { padding: 0 4px; font-size: 13px; }
}
@media (min-width: 600px) {
  .card { padding: 20px; }
  .card.eroe { padding: 24px; }
  .eroe .altri { flex-direction: row; row-gap: 4px; flex-wrap: wrap; padding-right: 132px; }
  .eroe .spiega { padding-right: 160px; }
  .termo { right: 24px; bottom: 84px; }
  .riquadri { grid-template-columns: repeat(4, minmax(0, 1fr)); }
    .segmenti { max-width: 400px; }
}
@media (min-width: 840px) {
  body { padding-left: calc(88px + env(safe-area-inset-left, 0px)); padding-bottom: 24px; }
  .nav {
    top: 0; right: auto; width: calc(88px + env(safe-area-inset-left, 0px)); height: auto;
    flex-direction: column; justify-content: flex-start; align-items: stretch; gap: 16px; padding-top: calc(72px + var(--sopra));
  }
  .nav a { flex: none; }
  .testata { left: calc(88px + env(safe-area-inset-left, 0px)); padding: var(--sopra) max(16px, calc((100% - 88px - 1088px) / 2)) 0; }
  .griglia { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 16px; align-items: stretch; }
  .larga { grid-column: 1 / -1; }
  #s-adesso { grid-auto-flow: dense; }   /* le temperature restano accanto alla casa */
  .gg-grafici { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 24px; }
  .meteo { margin-top: 16px; }
  #avvisi:not(:empty) { gap: 16px; margin-bottom: 16px; }
  .periodo { display: flex; justify-content: space-between; align-items: center; }
  .periodo .segmenti { width: 360px; }
  .giorni { width: 380px; }
}
.ferme *, .ferme *::before, .ferme *::after { animation: none !important; transition: none !important; }
@media (prefers-reduced-motion: reduce) { *, *::before, *::after { animation: none !important; transition: none !important; } }
</style>
</head>
<body>

<svg width="0" height="0" style="position:absolute" aria-hidden="true">
  <symbol id="i-casa" viewBox="0 0 24 24"><path d="M10 20v-6h4v6h5v-8h3L12 3 2 12h3v8z"/></symbol>
  <symbol id="i-storico" viewBox="0 0 24 24"><path d="M5 9.2h3.4V19H5zM10.3 5h3.4v14h-3.4zm5.3 8H19v6h-3.4z"/></symbol>
  <symbol id="i-ingr" viewBox="0 0 24 24"><path d="M19.14 12.94c.04-.3.06-.61.06-.94 0-.32-.02-.64-.07-.94l2.03-1.58c.18-.14.23-.41.12-.61l-1.92-3.32c-.12-.22-.37-.29-.59-.22l-2.39.96c-.5-.38-1.03-.7-1.62-.94l-.36-2.54c-.04-.24-.24-.41-.48-.41h-3.84c-.24 0-.43.17-.47.41l-.36 2.54c-.59.24-1.13.57-1.62.94l-2.39-.96c-.22-.08-.47 0-.59.22L2.74 8.87c-.12.21-.08.47.12.61l2.03 1.58c-.05.3-.09.63-.09.94s.02.64.07.94l-2.03 1.58c-.18.14-.23.41-.12.61l1.92 3.32c.12.22.37.29.59.22l2.39-.96c.5.38 1.03.7 1.62.94l.36 2.54c.05.24.24.41.48.41h3.84c.24 0 .44-.17.47-.41l.36-2.54c.59-.24 1.13-.56 1.62-.94l2.39.96c.22.08.47 0 .59-.22l1.92-3.32c.12-.22.07-.47-.12-.61l-2.01-1.58zM12 15.6c-1.98 0-3.6-1.62-3.6-3.6s1.62-3.6 3.6-3.6 3.6 1.62 3.6 3.6-1.62 3.6-3.6 3.6z"/></symbol>
  <symbol id="i-sole" viewBox="0 0 24 24"><path d="M6.76 4.84l-1.8-1.79-1.41 1.41 1.79 1.79 1.42-1.41zM4 10.5H1v2h3v-2zm9-9.95h-2V3.5h2V.55zm7.45 3.91l-1.41-1.41-1.79 1.79 1.41 1.41 1.79-1.79zm-3.21 13.7l1.79 1.8 1.41-1.41-1.8-1.79-1.4 1.4zM20 10.5v2h3v-2h-3zm-8-5c-3.31 0-6 2.69-6 6s2.69 6 6 6 6-2.69 6-6-2.69-6-6-6zm-1 16.95h2V19.5h-2v2.95zm-7.45-3.91l1.41 1.41 1.79-1.8-1.41-1.41-1.79 1.8z"/></symbol>
  <symbol id="i-avviso" viewBox="0 0 24 24"><path d="M1 21h22L12 2 1 21zm12-3h-2v-2h2v2zm0-4h-2v-4h2v4z"/></symbol>
  <symbol id="i-info" viewBox="0 0 24 24"><path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm1 15h-2v-6h2v6zm0-8h-2V7h2v2z"/></symbol>
  <symbol id="i-ok" viewBox="0 0 24 24"><path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm-2 15l-5-5 1.41-1.41L10 14.17l7.59-7.59L19 8l-9 9z"/></symbol>
  <symbol id="i-spunta" viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41z"/></symbol>
  <symbol id="i-attesa" viewBox="0 0 24 24"><path d="M6 2v6l4 4-4 4v6h12v-6l-4-4 4-4V2H6z"/></symbol>
  <symbol id="i-nuvola-no" viewBox="0 0 24 24"><path d="M19.35 10.04C18.67 6.59 15.64 4 12 4c-1.48 0-2.85.43-4.01 1.17l1.46 1.46C10.21 6.23 11.08 6 12 6c3.04 0 5.5 2.46 5.5 5.5v.5H19c1.66 0 3 1.34 3 3 0 1.13-.64 2.11-1.56 2.62l1.45 1.45C23.16 18.16 24 16.68 24 15c0-2.64-2.05-4.78-4.65-4.96zM3 5.27l2.75 2.74C2.56 8.15 0 10.77 0 14c0 3.31 2.69 6 6 6h11.73l2 2L21 20.73 4.27 4 3 5.27zM7.73 10l8 8H6c-2.21 0-4-1.79-4-4s1.79-4 4-4h1.73z"/></symbol>
  <symbol id="i-meteo" viewBox="0 0 24 24"><path d="M15 13V5c0-1.660-1.340-3-3-3S9 3.340 9 5v8c-1.210.910-2 2.370-2 4 0 2.760 2.240 5 5 5s5-2.240 5-5c0-1.630-.790-3.090-2-4zm-4-8c0-.550.450-1 1-1s1 .450 1 1h-1v1h1v2h-1v1h1v2h-2V5z"/></symbol>
  <symbol id="i-nuvola" viewBox="0 0 24 24"><path d="M19.350 10.040C18.670 6.590 15.640 4 12 4 9.110 4 6.600 5.640 5.350 8.040 2.340 8.360 0 10.910 0 14c0 3.310 2.690 6 6 6h13c2.760 0 5-2.240 5-5 0-2.640-2.050-4.780-4.650-4.960z"/></symbol>
  <symbol id="i-velato" viewBox="0 0 24 24"><path d="M9 1h2v3H9zM1 9h3v2H1zM3.300 4.700l1.400-1.400 2.100 2.100-1.400 1.400zM13.200 5.400l2.100-2.100 1.400 1.400-1.600 1.600A7 7 0 0 0 13.200 5.400zM10 5.500a4.500 4.500 0 0 1 2 .500A7.200 7.200 0 0 0 7.200 10 5.600 5.600 0 0 0 5.700 11.400 4.500 4.500 0 0 1 10 5.500zM19.900 13.100a5.800 5.800 0 0 0-11-1.200A4.600 4.600 0 0 0 9.400 21h9.800a4 4 0 0 0 .700-7.900z"/></symbol>
  <symbol id="i-pioggia" viewBox="0 0 24 24"><path d="M18.200 7.100A6.500 6.500 0 0 0 5.800 5.700 5 5 0 0 0 6 15.500h11.500a4.200 4.200 0 0 0 .700-8.400z"/><path d="M8 17.500l-1.500 4M13 17.500l-1.500 4M18 17.500l-1.500 4" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></symbol>
  <symbol id="i-neve" viewBox="0 0 24 24"><path d="M18.200 7.100A6.500 6.500 0 0 0 5.800 5.700 5 5 0 0 0 6 15.500h11.500a4.200 4.200 0 0 0 .700-8.400z"/><circle cx="7" cy="18.500" r="1.400"/><circle cx="12" cy="18.500" r="1.400"/><circle cx="17" cy="18.500" r="1.400"/><circle cx="9.500" cy="22" r="1.400"/><circle cx="14.500" cy="22" r="1.400"/></symbol>
  <symbol id="i-temporale" viewBox="0 0 24 24"><path d="M18.200 7.100A6.500 6.500 0 0 0 5.800 5.700 5 5 0 0 0 6 15.500h3.500l3-5h3.800l-1.800 3.500h3.500l-1.200 1.500h.700a4.200 4.200 0 0 0 .700-8.400z"/><path d="M13 11.500L9 18h3l-1.500 5.500L16 16h-3.200l1.700-4.500z"/></symbol>
  <symbol id="i-nebbia" viewBox="0 0 24 24"><path d="M4 7h13M7 11h14M3 15h14M7 19h11" fill="none" stroke="currentColor" stroke-width="2.200" stroke-linecap="round"/></symbol>
  <symbol id="i-goccia" viewBox="0 0 24 24"><path d="M12 2c-5.330 4.550-8 8.480-8 11.800 0 4.980 3.800 8.200 8 8.200s8-3.220 8-8.200c0-3.320-2.670-7.250-8-11.800z"/></symbol>
  <symbol id="i-ombra" viewBox="0 0 24 24"><path d="M17 12h2L12 2 5.050 12H7l-3.900 6h6.920v4h3.950v-4H21z"/></symbol>
  <symbol id="i-calendario" viewBox="0 0 24 24"><path d="M20 3h-1V1h-2v2H7V1H5v2H4c-1.100 0-2 .900-2 2v16c0 1.100.900 2 2 2h16c1.100 0 2-.900 2-2V5c0-1.100-.900-2-2-2zm0 18H4V8h16v13z"/></symbol>
  <symbol id="i-fulmine" viewBox="0 0 24 24"><path d="M7 2v11h3v9l7-12h-4l4-8z"/></symbol>
  <symbol id="i-sin" viewBox="0 0 24 24"><path d="M15.41 7.41L14 6l-6 6 6 6 1.41-1.41L10.83 12z"/></symbol>
  <symbol id="i-des" viewBox="0 0 24 24"><path d="M10 6L8.59 7.41 13.17 12l-4.58 4.59L10 18l6-6z"/></symbol>
  <symbol id="i-freccia" viewBox="0 0 24 24"><path d="M12 3.500l-7.500 7.500 1.800 1.800 4.400-4.400V20.500h2.600V8.400l4.400 4.400 1.800-1.800z"/></symbol>
  <symbol id="i-giu" viewBox="0 0 24 24"><path d="M16.59 8.59L12 13.17 7.41 8.59 6 10l6 6 6-6z"/></symbol>
</svg>

<header class="testata">
  <h1 id="titolo">Stazione meteo Cesana</h1>
  <div class="stato" id="stato" role="status"><svg class="ico" aria-hidden="true"><use href="#i-attesa"/></svg><span>Mi collego…</span></div>
</header>

<nav class="nav" aria-label="Sezioni">
  <a href="#adesso"><span class="pillola"><svg class="ico" aria-hidden="true"><use href="#i-casa"/></svg></span>Adesso</a>
  <a href="#previsioni"><span class="pillola"><svg class="ico" aria-hidden="true"><use href="#i-calendario"/></svg></span>Previsioni</a>
  <a href="fulldata.php"><span class="pillola"><svg class="ico" aria-hidden="true"><use href="#i-storico"/></svg></span>Tutti i dati</a>
  <a href="#impostazioni"><span class="pillola"><svg class="ico" aria-hidden="true"><use href="#i-ingr"/></svg></span>Impostazioni</a>
</nav>

<main>
  <div id="avvisi" role="alert"></div>

  <!-- ADESSO -->
  <section id="s-adesso" class="griglia" aria-label="Adesso">
    <div class="card eroe tocca">
      <h2>Fuori ci sono</h2>
      <button class="apri" type="button" data-vai="storico:g-temp" aria-label="Vedi il grafico della temperatura delle ultime 24 ore"><svg class="ico" aria-hidden="true"><use href="#i-des"/></svg></button>
      <p class="grande" id="fuori">--</p>
      <p class="altri"><span>Umidità <b id="e-umid">--</b></span><span>Pressione <b id="e-pres">--</b></span><span>Quota neve <b id="e-neve">--</b></span></p>
      <p class="spiega" id="spiega">Aspetto la prima lettura.</p>
      <div class="scena">
        <svg viewBox="0 0 460 206" role="img" aria-label="Disegno del paesaggio con il tempo di adesso, la casa e il fiume">
          <path class="sc-monte-a" d="M8 172 96 84l46 44 62-72 84 86 50-40 114 70z"/>
          <path class="sc-neve-cima" d="M204 56l-19 22 12-3 8 9 10-8 11 2z"/>
          <path class="sc-monte-b" d="M8 172l70-42 60 30 74-40 90 44 64-28 86 36z"/>
          <g class="cielo" id="cielo">
            <g class="c-sole">
              <path class="c-raggi" stroke="#f5a300" stroke-width="4" stroke-linecap="round" d="M70 12v8M70 64v8M40 42h8M92 42h8M48.800 20.800l5.600 5.600M85.600 57.600l5.600 5.600M48.800 63.200l5.600-5.600M85.600 26.400l5.600-5.600"/>
              <circle cx="70" cy="42" r="15" fill="#f5a300"/>
            </g>
            <g class="c-notte">
              <path fill="#ffd978" d="M78 60a21 21 0 1 1-2-40 17 17 0 0 0 2 40z"/>
              <g fill="#ffd978"><circle class="c-stella" cx="112" cy="20" r="2.200"/><circle class="c-stella" cx="150" cy="48" r="1.800"/><circle class="c-stella" cx="24" cy="30" r="1.800"/><circle class="c-stella" cx="268" cy="24" r="2.200"/><circle class="c-stella" cx="330" cy="56" r="1.800"/><circle class="c-stella" cx="364" cy="20" r="2.200"/></g>
            </g>
            <g class="c-pioggia"><path class="c-goccia" d="M66 78l-16 56M92 78l-16 56M118 78l-16 56M240 66l-22 78M270 66l-22 78M300 66l-22 78M330 66l-22 78"/></g>
            <g class="c-neve"><path class="c-fiocco" d="M62 82v84M86 90v84M110 82v84M236 70v84M262 78v84M290 70v84M318 78v84"/></g>
            <g class="c-lampo"><path class="c-saetta" d="M282 62l-18 30h12l-6 24 24-34h-13l9-20z"/></g>
            <g class="c-nuvola"><path class="c-nube" d="M66 78a13 13 0 0 1-1.500-25.900A18 18 0 0 1 99 48a15 15 0 0 1 3 30z"/></g>
            <g class="c-nuvole"><path class="c-nube due" d="M238 66a16 16 0 0 1-2-31.900A23 23 0 0 1 281 28a19 19 0 0 1 22 8 15 15 0 0 1 6 30z"/></g>
            <g class="c-nebbia"><path class="c-banco" d="M20 118H150M60 138H230M200 112H340M260 132H350"/></g>
          </g>
          <path class="sc-terra" d="M8 172H452"/>
          <!-- albero -->
          <g class="sc-albero" id="sc-albero"><path class="sc-tronco" d="M106 171v-18"/><path class="sc-chioma" d="M106 104l-20 32h9l-12 22h46l-12-22h9z"/></g>
          <!-- casa -->
          <path class="sc-tetto" d="M222 94h11v28l-11-9z"/>
          <path class="sc-muro" d="M152 136 198 99l46 37v35H152z"/>
          <path class="sc-tetto" d="M198 88 138 136l7 8 53-43 53 43 7-8z"/>
          <rect class="sc-finestra" x="210" y="140" width="20" height="18" rx="2"/>
          <path class="sc-porta" d="M176 171v-25a3 3 0 0 1 3-3h12a3 3 0 0 1 3 3v25z"/>
          <!-- fiume -->
          <path class="sc-fiume via" id="sc-fiume" d="M14 190q27-8 54 0t54 0 54 0 54 0 54 0 54 0 54 0 54 0"/>
          <path class="punti k-prim" id="sc-acqua" d="M14 190q27-8 54 0t54 0 54 0 54 0 54 0 54 0 54 0 54 0"/>
        </svg>
        <p class="portata">Piave <b id="e-piave">--</b><span class="sub" id="e-piave-tr" hidden></span></p>
      </div>
      <!-- termometro: sempre alto metà del riquadro -->
      <svg class="termo" id="termo" viewBox="6 .8 98 169.4" role="img" aria-label="Termometro">
        <path class="sc-tacca" d="M40 30h7M40 60h7M40 90h7M40 120h7"/>
        <path class="sc-tubo" d="M16 12a10 10 0 0 1 20 0v124a18 18 0 1 1-20 0z"/>
        <circle class="sc-merc" cx="26" cy="151" r="12"/>
        <rect class="sc-merc sc-col" id="sc-col" x="21" y="12" width="10" height="134" rx="4" style="transform:scaleY(0)"/>
        <g class="sc-mm" id="sc-mm" style="display:none"><text x="52" y="34">max</text><text class="v" id="sc-max" x="52" y="52"></text><text x="52" y="104">min</text><text class="v" id="sc-min" x="52" y="122"></text></g>
      </svg>
    </div>

    <div class="card larga" id="c-pioggia" hidden>
      <h2 class="con-sub" id="pg-titolo">Pioggia prevista</h2>
      <p class="sub" id="pg-testo"></p>
      <div id="g-pioggia"></div>
    </div>

    <div class="card larga" id="c-giorni" hidden>
      <h2 class="con-sub">Prossimi 5 giorni</h2>
      <p class="sub">Tocca un giorno per il dettaglio</p>
      <div class="cinque" id="cinque"></div>
      <div id="gg" hidden>
        <div class="testa"><h3 id="gg-titolo" aria-live="polite"></h3><button class="tondino" id="gg-chiudi" type="button" aria-label="Chiudi il dettaglio"><svg class="ico" aria-hidden="true" style="transform:rotate(180deg)"><use href="#i-giu"/></svg></button></div>
        <div class="riquadri" id="gg-riq"></div>
        <div class="gg-grafici">
          <div><h3>Temperatura</h3><div id="g-gt"></div></div>
          <div><h3>Pioggia e neve</h3><div id="g-gp"></div></div>
          <div><h3>Nuvole, per altezza</h3><div id="g-gn"></div></div>
          <div><h3>Vento</h3><div id="g-gv"></div></div>
        </div>
      </div>
    </div>

    <div class="card tocca">
      <h2>Temperature</h2>
      <button class="apri" type="button" data-vai="storico:g-temp" aria-label="Vedi il grafico delle temperature delle ultime 24 ore"><svg class="ico" aria-hidden="true"><use href="#i-des"/></svg></button>
      <div class="temp" id="temp">
        <div class="voce"><span class="tondo rete"><svg class="ico" aria-hidden="true"><use href="#i-ombra"/></svg></span><span class="nome">All'ombra<span class="sub">--</span></span><b>--</b></div>
        <div class="voce"><span class="tondo sole"><svg class="ico" aria-hidden="true"><use href="#i-sole"/></svg></span><span class="nome">Al sole<span class="sub">--</span></span><b>--</b></div>
      </div>
      <dl class="elenco" id="confronto" style="margin-top:12px"></dl>
    </div>

    <div class="card tocca">
      <h2>Umidità</h2>
      <button class="apri" type="button" data-vai="storico:g-umid" aria-label="Vedi il grafico dell'umidità delle ultime 24 ore"><svg class="ico" aria-hidden="true"><use href="#i-des"/></svg></button>
      <div class="anello-box">
        <div class="anello">
          <svg viewBox="0 0 148 148" aria-hidden="true"><circle class="fondo" cx="74" cy="74" r="68"/><circle class="arco" id="arco" cx="74" cy="74" r="68" stroke-dasharray="427.26" stroke-dashoffset="427.26" style="opacity:0;stroke:var(--primary)"/></svg>
          <div class="num" id="umid">--</div>
        </div>
        <div class="testo"><b id="u-stato">--</b><p class="sub" id="u-spiega"></p></div>
      </div>
    </div>

    <div class="card tocca">
      <h2>Fiume Piave</h2>
      <button class="apri" type="button" data-vai="storico:g-piave" aria-label="Vedi il grafico dell'acqua nel Piave delle ultime 24 ore"><svg class="ico" aria-hidden="true"><use href="#i-des"/></svg></button>
      <div class="voce"><span class="tondo neutro"><svg class="ico" aria-hidden="true"><use href="#i-goccia"/></svg></span><span class="nome" id="p-stato">--</span><b id="p-val">--</b></div>
      <dl class="elenco" id="p-dati"></dl>
    </div>

    <div class="card larga">
      <h2 class="con-sub">Nelle prossime ore</h2>
      <p class="sub">Previsioni, non misure della stazione</p>
      <div class="riquadri" id="prossime"></div>
    </div>

    <div class="card larga" id="c-nuvole" hidden>
      <h2 class="con-sub">Nuvole nelle prossime 12 ore</h2>
      <p class="sub" id="nv-testo"></p>
      <div id="g-nuvole"></div>
      <p class="nota">Più il colore di una fascia è pieno, più quella parte di cielo è coperta. Tocca un'ora per leggere le percentuali.</p>
    </div>

    <div class="card larga" id="c-zero" hidden>
      <h2 class="con-sub">Zero termico</h2>
      <p class="sub" id="z-testo"></p>
      <div id="g-zero"></div>
      <p class="nota">È la quota, sul livello del mare, sopra la quale l'aria è sotto 0 °C. È una previsione per le prossime 48 ore, non una misura della stazione.</p>
    </div>

    <div class="card larga">
      <h2 class="con-sub">Pressione dell'aria</h2>
      <p class="sub" id="pr-testo">--</p>
      <div id="g-pres"></div>
    </div>
  </section>

  <!-- PREVISIONI -->
  <section id="s-previsioni" class="griglia" aria-label="Previsioni" hidden>
    <div class="card larga">
      <h2>Prossimi 7 giorni</h2>
      <div id="pv-giorni"></div>
    </div>
    <div class="card">
      <h2 class="con-sub">Temperatura</h2>
      <p class="sub">Prossime 48 ore</p>
      <div id="g-ptemp"></div>
    </div>
    <div class="card">
      <h2 class="con-sub">Pioggia e neve</h2>
      <p class="sub">Ora per ora, prossime 24 ore</p>
      <div id="g-ppiog"></div>
      <details id="t-ppiog"><summary>Vedi i numeri<svg class="ico" aria-hidden="true"><use href="#i-giu"/></svg></summary><div></div></details>
    </div>
    <div class="card larga">
      <h2 class="con-sub">Vento</h2>
      <p class="sub">Prossime 48 ore</p>
      <div id="g-pvento"></div>
    </div>
    <p class="nota larga">Previsioni calcolate da <a href="https://open-meteo.com" target="_blank" rel="noopener">Open-Meteo</a> per Cesana. Possono differire dalle misure della stazione.</p>
  </section>

  <!-- STORICO -->
  <section id="s-storico" class="griglia" aria-label="Storico" hidden>
    <div class="larga periodo">
      <div class="segmenti" id="per-tipo" role="group" aria-label="Periodo"></div>
      <div class="giorni">
        <button class="tondino" id="per-prima" type="button" aria-label="Periodo precedente"><svg class="ico" aria-hidden="true"><use href="#i-sin"/></svg></button>
        <span class="etich" id="per-nome" aria-live="polite"></span>
        <button class="tondino" id="per-dopo" type="button" aria-label="Periodo successivo"><svg class="ico" aria-hidden="true"><use href="#i-des"/></svg></button>
      </div>
    </div>
    <div class="card larga">
      <h2>In breve</h2>
      <div class="riquadri" id="st-tot"></div>
      <p class="nota" id="st-nota" hidden></p>
    </div>
    <div class="card larga">
      <h2 class="con-sub">Temperature</h2>
      <p class="sub" id="st-t-sub"></p>
      <div id="g-temp"></div>
      <details id="t-temp"><summary>Vedi i numeri<svg class="ico" aria-hidden="true"><use href="#i-giu"/></svg></summary><div></div></details>
    </div>
    <div class="card">
      <h2 class="con-sub">Umidità fuori</h2>
      <p class="sub" id="st-u-sub"></p>
      <div id="g-umid"></div>
    </div>
    <div class="card">
      <h2 class="con-sub">Acqua nel Piave</h2>
      <p class="sub" id="st-p-sub"></p>
      <div id="g-piave"></div>
    </div>
  </section>

  <!-- IMPOSTAZIONI -->
  <section id="s-impostazioni" class="griglia" aria-label="Impostazioni" hidden>
    <div class="card">
      <h2>Aspetto</h2>
      <div class="segmenti" id="tema" role="group" aria-label="Tema"></div>
      <div class="riga-int">
        <span id="anim-l">Animazioni<br><span class="sub">Sole, nuvole e pioggia in movimento</span></span>
        <button class="interr" id="anim" type="button" role="switch" aria-labelledby="anim-l"></button>
      </div>
    </div>
    <details class="card"><summary>Dettagli tecnici<svg class="ico" aria-hidden="true"><use href="#i-giu"/></svg></summary><dl class="elenco" id="i-tec"></dl></details>
    <p class="nota larga">Le impostazioni restano solo su questo dispositivo e valgono anche per la pagina dell'energia.</p>
  </section>

  <a class="card meteo" href="energia.html">
    <span class="tondo"><svg class="ico" aria-hidden="true"><use href="#i-fulmine"/></svg></span>
    <span class="nome"><b>Energia di casa</b><span class="sub">Sole, batteria e rete</span></span>
    <svg class="ico" aria-hidden="true"><use href="#i-des"/></svg>
  </a>
  <a class="card meteo" href="fulldata.php">
    <span class="tondo"><svg class="ico" aria-hidden="true"><use href="#i-meteo"/></svg></span>
    <span class="nome"><b>Tutti i dati</b><span class="sub">La pagina completa della stazione</span></span>
    <svg class="ico" aria-hidden="true"><use href="#i-des"/></svg>
  </a>
</main>

<noscript><p style="padding:16px">Per vedere i dati attiva JavaScript nel browser.</p></noscript>

<script>
(function () {
'use strict';
var API = 'meteo_api.php', OGNI = 15000, VECCHIO = 600;
var $ = function (id) { return document.getElementById(id); };

/* ---------- Memoria e formati ---------- */
var memoria = {
  leggi: function (k) { try { return localStorage.getItem('energia-' + k); } catch (e) { return null; } },
  scrivi: function (k, v) { try { if (v === null) localStorage.removeItem('energia-' + k); else localStorage.setItem('energia-' + k, v); } catch (e) {} }
};
var manca = function (v) { return v === null || v === undefined || !isFinite(v); };
var fmts = {};
function n(v, dec) {
  if (manca(v)) return '--';
  dec = dec || 0;
  var f = fmts[dec] || (fmts[dec] = new Intl.NumberFormat('it-IT', { minimumFractionDigits: dec, maximumFractionDigits: dec }));
  return f.format(Math.abs(v) < Math.pow(10, -dec) / 2 ? 0 : v);
}
var con = function (v, dec, u) { return manca(v) ? '--' : n(v, dec) + '\u00a0' + u; };
var ROMA = 'Europe/Rome';
var oraF = new Intl.DateTimeFormat('it-IT', { hour: '2-digit', minute: '2-digit', timeZone: ROMA });
var dataOraF = new Intl.DateTimeFormat('it-IT', { day: 'numeric', month: 'long', hour: '2-digit', minute: '2-digit', timeZone: ROMA });
var isoF = new Intl.DateTimeFormat('en-CA', { year: 'numeric', month: '2-digit', day: '2-digit', timeZone: ROMA });
var giornoF = new Intl.DateTimeFormat('it-IT', { weekday: 'long', day: 'numeric', timeZone: ROMA });
var corto = new Intl.DateTimeFormat('it-IT', { weekday: 'short', timeZone: ROMA });
var ora = function (ts) { return oraF.format(ts * 1000); };
var iso = function (ts) { return isoF.format(ts * 1000); };
function quando(ts, adesso) { return !ts ? 'mai' : iso(ts) === iso(adesso) ? 'alle ' + ora(ts) : 'il ' + dataOraF.format(ts * 1000); }
var MESI = ['gennaio', 'febbraio', 'marzo', 'aprile', 'maggio', 'giugno', 'luglio', 'agosto', 'settembre', 'ottobre', 'novembre', 'dicembre'];
var icona = function (i) { return '<svg class="ico" aria-hidden="true"><use href="#i-' + i + '"/></svg>'; };
var html = function (el, h) { if (el._h !== h) { el._h = h; el.innerHTML = h; } };
/* r: [etichetta, valore, nota, dove portare al tocco] */
var riquadri = function (el, r) {
  html(el, r.map(function (x) {
    return (x[3] ? '<button type="button" class="riq" data-vai="' + x[3] + '">' + icona('des') : '<div class="riq">') + '<span class="e">' + x[0] + '</span><span class="v">' + x[1] + '</span>' +
      (x[2] ? '<span class="n">' + x[2] + '</span>' : '') + (x[3] ? '<span class="sr">Vedi il grafico</span></button>' : '</div>');
  }).join(''));
};
var elenco = function (el, r) { html(el, r.map(function (x) { return '<div><dt>' + x[0] + '</dt><dd>' + x[1] + '</dd></div>'; }).join('')); };

function chiedi(q) {
  var c = new AbortController(), t = setTimeout(function () { c.abort(); }, 10000);
  return fetch(API + (q ? '?' + q : ''), { cache: 'no-store', signal: c.signal }).then(function (r) {
    if (!r.ok) throw new Error('server');
    return r.json();
  }).finally(function () { clearTimeout(t); });
}

/* ---------- Previsioni (Open-Meteo) ---------- */
var PREV = 'https://api.open-meteo.com/v1/forecast?latitude=46.0186&longitude=11.9931'
  + '&current=weather_code,is_day,wind_speed_10m'
  + '&hourly=temperature_2m,precipitation,precipitation_probability,wind_speed_10m,weather_code,cloud_cover,cloud_cover_low,cloud_cover_mid,cloud_cover_high,freezing_level_height'
  + '&daily=weather_code,temperature_2m_max,temperature_2m_min,precipitation_probability_max,precipitation_sum,sunrise,sunset'
  + '&forecast_days=7&timezone=Europe%2FRome&timeformat=unixtime';
var prev = null, prevTs = 0, prevErr = false;
/* codice → [parole, icona, cosa disegnare nel cielo] */
function tempo(c) {
  if (manca(c)) return null;
  if (c === 0) return ['Sereno', 'sole', 'astro'];
  if (c === 1) return ['Quasi sereno', 'sole', 'astro'];
  if (c === 2) return ['Poco nuvoloso', 'velato', 'astro nuvola'];
  if (c === 3) return ['Coperto', 'nuvola', 'nuvola nuvole'];
  if (c === 45 || c === 48) return ['Nebbia', 'nebbia', 'nebbia'];
  if (c >= 51 && c <= 57) return ['Pioggerella', 'pioggia', 'nuvola nuvole pioggia'];
  if (c >= 61 && c <= 67) return [c === 61 ? 'Pioggia debole' : c === 65 ? 'Pioggia forte' : 'Pioggia', 'pioggia', 'nuvola nuvole pioggia'];
  if (c >= 71 && c <= 77) return ['Neve', 'neve', 'nuvola nuvole neve'];
  if (c >= 80 && c <= 82) return ['Rovesci', 'pioggia', 'nuvola nuvole pioggia'];
  if (c === 85 || c === 86) return ['Rovesci di neve', 'neve', 'nuvola nuvole neve'];
  if (c >= 95) return ['Temporale', 'temporale', 'nuvola nuvole pioggia lampo'];
  return null;
}
function caricaPrevisioni() {
  var c = new AbortController(), t = setTimeout(function () { c.abort(); }, 10000);
  return fetch(PREV, { signal: c.signal }).then(function (r) { if (!r.ok) throw new Error('previsioni'); return r.json(); })
    .then(function (d) { if (!d.hourly || !d.daily) throw new Error('previsioni'); prev = d; prevTs = Date.now(); prevErr = false; }, function () { prevErr = true; })
    .then(function () { clearTimeout(t); if (Date.now() - prevTs > 3 * 3600000) prev = null; disegna(); previsioni(); });
}
var adessoTs = function () { return ultimo && Date.now() - arrivato < 60000 ? ultimo.ora : Math.floor(Date.now() / 1000); };
/* Indici delle ore previste da questa ora in avanti. */
function ore(quante) {
  if (!prev) return [];
  var da = adessoTs() - 3600, o = [];
  prev.hourly.time.forEach(function (t, i) { if (t > da && o.length < quante) o.push(i); });
  return o;
}
/* L'acqua di un'ora porta il timestamp della FINE di quell'ora (12:00 = 11-12):
   qui gli indici partono dall'ora in corso, e l'ora da mostrare è inizio(i). */
function oreAcqua(quante) {
  if (!prev) return [];
  var adesso = adessoTs(), o = [];
  prev.hourly.time.forEach(function (t, i) { if (t > adesso && o.length < quante) o.push(i); });
  return o;
}
var inizio = function (i) { return prev.hourly.time[i] - 3600; };
var numOra = function (t) { return parseInt(ora(t), 10); };
/* Stima: la neve di solito arriva circa 300 m sotto lo zero termico. */
var quotaNeve = function (zero) { return Math.max(0, Math.round((zero - 300) / 100) * 100); };
var massimo = function (a) { a = a.filter(function (v) { return !manca(v); }); return a.length ? Math.max.apply(null, a) : null; };
var gradi = function (v) { return manca(v) ? '--' : n(v, 1) + '\u00a0°C'; };
/* Il codice del giorno di Open-Meteo può dire pioggerella anche con 0 mm in tutte le ore:
   se nelle ore del giorno non cade niente si usa il tempo peggiore senza acqua.
   ist: ore del giorno; acq: ore con l'acqua del giorno (timestamp a fine ora). */
function giornata(k) {
  var d = prev.daily, h = prev.hourly, g = iso(d.time[k]), c = d.weather_code[k], ist = [], acq = [];
  h.time.forEach(function (t, i) { if (iso(t) === g) ist.push(i); if (iso(t - 3600) === g) acq.push(i); });
  var mm = acq.length ? acq.reduce(function (s, i) { return s + (h.precipitation[i] || 0); }, 0) : d.precipitation_sum[k];
  if (c >= 51 && acq.length && !acq.some(function (i) { return h.precipitation[i] >= .1; })) {
    c = massimo(ist.map(function (i) { return h.weather_code[i]; }).filter(function (v) { return v < 51; }));
    if (manca(c)) c = 3;
  }
  return { w: tempo(c) || ['--', 'nuvola'], mm: mm, ist: ist, acq: acq };
}

function previsioni() {
  var no = prevErr ? 'Non riesco a caricare le previsioni. Controlla la connessione: riprovo da solo.' : 'Carico le previsioni…';
  if (!prev) html($('pv-giorni'), '<p class="sub">' + no + '</p>');
  else {
    var d = prev.daily;
    html($('pv-giorni'), d.time.map(function (t, i) {
      var gi = giornata(i), w = gi.w, k = iso(t), mm = gi.mm;
      var nome = k === iso(adessoTs()) ? 'Oggi' : k === iso(adessoTs() + 86400) ? 'Domani' : giornoF.format(t * 1000);
      return k < iso(adessoTs()) ? '' : '<div class="giorno"><span class="tondo ' + (w[1] === 'sole' ? 'sole' : 'neutro') + '">' + icona(w[1]) + '</span><span class="nome"><b>' + nome + '</b><span class="sub">' + w[0] + (mm >= .5 ? ', ' + n(mm, mm < 10 ? 1 : 0) + ' mm' : '') + '</span></span>' +
        '<span class="acqua"><span class="sr">Probabilità di pioggia </span>' + icona('goccia') + (manca(d.precipitation_probability_max[i]) ? '--' : n(d.precipitation_probability_max[i]) + '%') + '</span>' +
        '<span class="tt"><span class="sr">Massima </span><b>' + n(d.temperature_2m_max[i]) + '°</b> <span class="sub"><span class="sr">minima </span>' + n(d.temperature_2m_min[i]) + '°</span></span></div>';
    }).join(''));
  }
  var h = prev && prev.hourly, i48 = ore(48), i24h = ore(24), i24 = oreAcqua(24);
  var linea48 = function (campo, x) {
    return Object.assign({
      tipo: 'linee', da: i48.length ? h.time[i48[0]] : 0, a: i48.length ? h.time[i48[i48.length - 1]] : 1, vuoto: no,
      righe: i48.map(function (i) { return { t: h.time[i], v: [h[campo][i]] }; }),
      tacche: function (W) { return i48.filter(function (i) { return parseInt(ora(h.time[i]), 10) % (W < 420 ? 12 : 6) === 0; }).map(function (i) { return [h.time[i], ora(h.time[i])]; }); },
      titolo: function (k) { return quandoOra(h.time[i48[k]]); }
    }, x);
  };
  gPT.dati(linea48('temperature_2m', { unita: '°C', valore: gradi, descr: 'Temperatura prevista nelle prossime 48 ore.', serie: [{ nome: 'Fuori', colore: C.ombra }] }));
  var zero = h && h.freezing_level_height || [], z24 = i24h.map(function (i) { return zero[i]; }).filter(function (v) { return !manca(v); });
  $('c-zero').hidden = !z24.length;
  if (z24.length) {
    var dieci = function (v) { return n(Math.round(v / 10) * 10) + '\u00a0m'; };
    var za = zero[i24h[0]], lo = Math.min.apply(null, z24), hi = Math.max.apply(null, z24);
    var zn = i24.filter(function (i) { return h.precipitation[i] >= .1 && !manca(zero[i]); }).map(function (i) { return zero[i]; });
    var qn = zn.length ? quotaNeve(Math.min.apply(null, zn)) : null;
    $('z-testo').textContent = (manca(za) ? '' : 'Adesso a circa ' + dieci(za) + '. ') + (dieci(lo) === dieci(hi) ? 'Stabile nelle prossime 24 ore.' : 'Nelle prossime 24 ore tra ' + n(Math.round(lo / 10) * 10) + ' e ' + dieci(hi) + '.') +
      (qn === null ? '' : qn <= 300 ? ' Con le precipitazioni previste la neve può arrivare fino a Cesana.' : ' Con le precipitazioni previste la neve può scendere fino a circa ' + n(qn) + '\u00a0m.');
    gZero.dati(linea48('freezing_level_height', { unita: 'm', passoMin: 100, valore: function (v) { return con(v, 0, 'm'); }, descr: 'Quota dello zero termico prevista nelle prossime 48 ore.', serie: [{ nome: 'Zero termico', colore: C.ombra }] }));
  }
  gPV.dati(linea48('wind_speed_10m', { unita: 'km/h', min: 0, minimo: 10, valore: function (v) { return con(v, 0, 'km/h'); }, descr: 'Vento previsto nelle prossime 48 ore.', serie: [{ nome: 'Vento', colore: C.altro }] }));
  var secco = i24.length && !massimo(i24.map(function (i) { return h.precipitation[i]; }));
  gPP.dati({
    tipo: 'barre', unita: 'mm', vuoto: no, descr: 'Pioggia o neve prevista ora per ora.', minimo: 1,
    serie: [{ nome: 'Acqua', colore: C.altro }], righe: i24.map(function (i) { return { t: inizio(i), v: [secco ? null : h.precipitation[i]] }; }),
    vuotoExtra: secco, tacche: function (W) { return i24.map(function (i, k) { return [k, String(numOra(inizio(i)))]; }).filter(function (x) { return x[1] % (W < 420 ? 6 : 3) === 0; }); },
    valore: function (v) { return con(v, 1, 'mm'); }, titolo: function (k) { return quandoOra(inizio(i24[k])); },
    extra: function (k) { var p = h.precipitation_probability[i24[k]]; return manca(p) ? null : ['Probabilità', n(p) + '%']; }
  });
  if (secco) $('g-ppiog').innerHTML = '<div class="vuoto">Nelle prossime 24 ore non è prevista né pioggia né neve.</div>';
  tabella('t-ppiog', ['Ora', 'Acqua (mm)', 'Probabilità'], secco ? [] : i24.map(function (i) { return [ora(inizio(i)), n(h.precipitation[i], 1), manca(h.precipitation_probability[i]) ? '--' : n(h.precipitation_probability[i]) + '%']; }));
}

/* ---------- Pioggia in arrivo: la scheda c'è solo se in 12 ore cade qualcosa ---------- */
function barreAcqua(idx, x) {
  var h = prev.hourly;
  return Object.assign({
    tipo: 'barre', unita: 'mm', minimo: 2, vuoto: 'La previsione non è disponibile.',
    serie: [{ nome: 'Acqua', colore: C.ombra }],
    righe: idx.map(function (i) { return { t: inizio(i), v: [h.precipitation[i]], p: h.precipitation_probability[i] }; }),
    valore: function (v) { return con(v, 1, 'mm'); },
    titolo: function (k) { return 'Dalle ' + ora(inizio(idx[k])) + ' alle ' + ora(h.time[idx[k]]); },
    extra: function (k) { var p = h.precipitation_probability[idx[k]]; return manca(p) ? null : ['Probabilità', n(p) + '%']; }
  }, x);
}
function pioggia() {
  var a = oreAcqua(12), h = prev && prev.hourly;
  var bagnate = a.filter(function (i) { return h.precipitation[i] >= .1; });
  $('c-pioggia').hidden = !bagnate.length;
  if (!bagnate.length) return;
  var neve = bagnate.filter(function (i) { var w = tempo(h.weather_code[i]); return w && w[1] === 'neve'; }).length;
  var tot = a.reduce(function (s, i) { return s + (h.precipitation[i] || 0); }, 0);
  var picco = bagnate.reduce(function (m, i) { return h.precipitation[i] > h.precipitation[m] ? i : m; });
  $('pg-titolo').textContent = !neve ? 'Pioggia prevista' : neve === bagnate.length ? 'Neve prevista' : 'Pioggia e neve previste';
  $('pg-testo').textContent = (bagnate[0] === a[0] ? 'Già in quest\'ora' : 'Dalle ' + ora(inizio(bagnate[0])) + ' circa') + '. In 12 ore ' + con(tot, 1, 'mm') +
    (bagnate.length > 1 ? ', il massimo dalle ' + ora(inizio(picco)) + ' alle ' + ora(h.time[picco]) : '') + '.';
  gPiog.dati(barreAcqua(a, {
    descr: 'Acqua prevista ora per ora nelle prossime 12 ore.', basso: true,
    tacche: function () { return a.map(function (i, k) { return [k, String(numOra(inizio(i)))]; }); }
  }));
}

/* ---------- Nuvole: quanto cielo è coperto, ora per ora, nelle prossime 12 ore ---------- */
var cielo = function (v) { return v < 20 ? 'sereno' : v < 50 ? 'poco nuvoloso' : v < 85 ? 'nuvoloso' : 'coperto'; };
function nuvole() {
  var h = prev && prev.hourly, a = ore(12).filter(function (i) { return !manca(h.cloud_cover[i]); });
  $('c-nuvole').hidden = !a.length;
  if (!a.length) return;
  var v0 = h.cloud_cover[a[0]];
  var su = a.reduce(function (m, i) { return h.cloud_cover[i] > h.cloud_cover[m] ? i : m; });
  var giu = a.reduce(function (m, i) { return h.cloud_cover[i] < h.cloud_cover[m] ? i : m; });
  var poi = h.cloud_cover[su] - v0 >= 25 ? ' Le nuvole aumentano: ' + n(h.cloud_cover[su]) + '% verso le ' + ora(h.time[su]) + '.' :
    v0 - h.cloud_cover[giu] >= 25 ? ' Il cielo si apre: ' + n(h.cloud_cover[giu]) + '% verso le ' + ora(h.time[giu]) + '.' : ' Più o meno così per tutte le 12 ore.';
  $('nv-testo').textContent = 'Alle ' + ora(h.time[a[0]]) + ' cielo ' + cielo(v0) + ' (' + n(v0) + '%).' + poi;
  /* Una fascia per altezza: più è scura, più quella parte di cielo è coperta. */
  gNuv.dati({
    tipo: 'fasce', vuoto: 'La previsione non è disponibile.',
    descr: 'Nuvole previste ora per ora nelle prossime 12 ore: alte, medie, basse e in totale.',
    serie: ['Alte', 'Medie', 'Basse', 'Totale'].map(function (x) { return { nome: x, colore: C.altro }; }),
    righe: a.map(function (i) { return { t: h.time[i], v: [h.cloud_cover_high[i], h.cloud_cover_mid[i], h.cloud_cover_low[i], h.cloud_cover[i]] }; }),
    valore: function (v) { return manca(v) ? '--' : n(v) + '%'; },
    titolo: function (k) { return quandoOra(h.time[a[k]]); },
    extra: function (k) { return ['Cielo', cielo(h.cloud_cover[a[k]])]; },
    tacche: function (W) { return a.map(function (i, k) { return [k, String(numOra(h.time[i]))]; }).filter(function (x) { return x[1] % (W < 420 ? 3 : 2) === 0; }); }
  });
}

/* ---------- Prossimi 5 giorni e dettaglio ---------- */
var scelto = null;
function cinque() {
  var d = prev && prev.daily, oggi = iso(adessoTs()), g = [];
  if (d) d.time.forEach(function (t, i) { if (iso(t) > oggi && g.length < 5) g.push(i); });
  $('c-giorni').hidden = !g.length;
  if (!g.length) return;
  html($('cinque'), g.map(function (i) {
    var w = giornata(i).w, t = d.time[i], p = d.precipitation_probability_max[i];
    var col = w[1] === 'sole' || w[1] === 'velato' ? ' sole' : w[1] === 'pioggia' || w[1] === 'temporale' || w[1] === 'neve' ? ' acqua' : '';
    return '<button type="button" data-g="' + iso(t) + '" aria-controls="gg" aria-label="' + giornoF.format(t * 1000) + ': ' + w[0] + ', massima ' + n(d.temperature_2m_max[i]) + '°, minima ' + n(d.temperature_2m_min[i]) + '°' + (manca(p) ? '' : ', probabilità di pioggia ' + n(p) + '%') + '">' +
      '<span class="g">' + corto.format(t * 1000).replace('.', '') + '</span>' + icona(w[1]).replace('class="ico"', 'class="ico' + col + '"') +
      '<b>' + n(d.temperature_2m_max[i]) + '°</b><span class="m">' + n(d.temperature_2m_min[i]) + '°</span><span class="p">' + (p >= 30 ? n(p) + '%' : '') + '</span></button>';
  }).join(''));
  var k = g.filter(function (i) { return iso(d.time[i]) === scelto; })[0];
  if (k === undefined) scelto = null;
  Array.prototype.forEach.call($('cinque').children, function (b) { b.setAttribute('aria-expanded', String(b.dataset.g === scelto)); });
  $('gg').hidden = scelto === null;
  if (scelto !== null) dettaglio(k);
}
function dettaglio(k) {
  var d = prev.daily, h = prev.hourly, gi = giornata(k), w = gi.w, ist = gi.ist, acq = gi.acq;
  var nubi = ist.map(function (i) { return h.cloud_cover[i]; }).filter(function (v) { return !manca(v); });
  var ve = massimo(ist.map(function (i) { return h.wind_speed_10m[i]; })), p = d.precipitation_probability_max[k];
  var tit = giornoF.format(d.time[k] * 1000) + (w ? ': ' + w[0].toLowerCase() : '');
  if ($('gg-titolo').textContent !== tit) $('gg-titolo').textContent = tit;
  riquadri($('gg-riq'), [
    ['Massima e minima', n(d.temperature_2m_max[k]) + '° / ' + n(d.temperature_2m_min[k]) + '°', nubi.length ? 'nuvole in media ' + n(nubi.reduce(function (a, b) { return a + b; }, 0) / nubi.length) + '%' : ''],
    ['Pioggia o neve', con(gi.mm, 1, 'mm'), manca(p) ? '' : 'probabilità ' + n(p) + '%'],
    ['Vento massimo', con(ve, 0, 'km/h'), manca(ve) ? '' : forzaVento(ve)],
    ['Alba e tramonto', ora(d.sunrise[k]) + ' – ' + ora(d.sunset[k])]
  ]);
  var ogni3 = function (idx, t) { return function () { return idx.map(function (i, j) { return [t ? h.time[i] : j, String(numOra(t ? h.time[i] : inizio(i)))]; }).filter(function (x) { return x[1] % 3 === 0; }); }; };
  var linea = function (campo, x) {
    return Object.assign({
      tipo: 'linee', basso: true, vuoto: 'La previsione non è disponibile.', da: h.time[ist[0]], a: h.time[ist[ist.length - 1]],
      righe: ist.map(function (i) { return { t: h.time[i], v: [h[campo][i]], c: h.weather_code[i] }; }),
      tacche: ogni3(ist, true), titolo: function (j) { return 'Ore ' + ora(h.time[ist[j]]); }
    }, x);
  };
  gGT.dati(linea('temperature_2m', { unita: '°C', valore: gradi, descr: 'Temperatura prevista nella giornata.', serie: [{ nome: 'Fuori', colore: C.ombra }],
    extra: function (j) { var w = tempo(h.weather_code[ist[j]]); return w && ['Tempo', w[0]]; } }));
  gGV.dati(linea('wind_speed_10m', { unita: 'km/h', min: 0, minimo: 10, valore: function (v) { return con(v, 0, 'km/h'); }, descr: 'Vento previsto nella giornata.', serie: [{ nome: 'Vento', colore: C.altro }] }));
  var asciutto = acq.length && !massimo(acq.map(function (i) { return h.precipitation[i]; }));
  gGP.dati(barreAcqua(asciutto ? [] : acq, { basso: true, vuoto: asciutto ? 'Non è prevista né pioggia né neve.' : 'La previsione non è disponibile.', descr: 'Acqua prevista ora per ora nella giornata.', tacche: ogni3(acq, false) }));
  gGN.dati({
    tipo: 'fasce', basso: true, vuoto: 'La previsione non è disponibile.', descr: 'Nuvole previste nella giornata, alte, medie, basse e in totale.',
    serie: ['Alte', 'Medie', 'Basse', 'Totale'].map(function (x) { return { nome: x, colore: C.altro }; }),
    righe: ist.map(function (i) { return { t: h.time[i], v: [h.cloud_cover_high[i], h.cloud_cover_mid[i], h.cloud_cover_low[i], h.cloud_cover[i]] }; }),
    valore: function (v) { return manca(v) ? '--' : n(v) + '%'; }, tacche: function () { return ist.map(function (i, j) { return [j, String(numOra(h.time[i]))]; }).filter(function (x) { return x[1] % 3 === 0; }); },
    titolo: function (j) { return 'Ore ' + ora(h.time[ist[j]]); }
  });
}
$('cinque').addEventListener('click', function (e) {
  var b = e.target.closest('button'); if (!b) return;
  scelto = scelto === b.dataset.g ? null : b.dataset.g;   /* un secondo tocco richiude */
  cinque();
  if (scelto !== null) $('gg').scrollIntoView({ block: 'nearest' });
});
$('gg-chiudi').addEventListener('click', function () {
  var b = $('cinque').querySelector('[aria-expanded="true"]');
  scelto = null; cinque(); if (b) b.focus();
});
var forzaVento = function (v) { return v < 12 ? 'debole' : v < 30 ? 'moderato' : v < 50 ? 'forte' : 'molto forte'; };
function quandoOra(t) { return (iso(t) === iso(adessoTs()) ? 'Oggi' : giornoF.format(t * 1000)) + ' alle ' + ora(t); }

/* ---------- Adesso ---------- */
var ultimo = null, arrivato = 0, fallite = 0;
var VUOTA = { valori: {}, oggi: {}, ultime24: {}, unOraFa: null, ieri: null, pressione: {} };

function piaveStato(v) {
  /* Stesse soglie della stazione meteo. */
  return manca(v) ? '--' : v > 100 ? 'In piena' : v <= 17 ? 'Poca acqua' : 'Normale';
}
/* La temperatura "fuori": la più bassa tra ombra e sole, o l'unica disponibile se un termometro non risponde. */
function minore(a, b) { return manca(a) ? b : manca(b) || b >= a ? a : b; }
function fuoriDi(x) { return x ? minore(x.ombra, x.sole) : null; }
/* Come fuoriDi(x), ma solo con i termometri che rispondono in v: così la variazione confronta gli stessi sensori. */
function fuoriCome(x, v) { return x ? minore(manca(v.ombra) ? null : x.ombra, manca(v.sole) ? null : x.sole) : null; }
/* Freccia accanto alla temperatura: rispetto a un'ora fa, sotto un quarto di grado è stabile e non c'è freccia. */
function freccia(v, u) {
  if (manca(v) || manca(u)) return '';
  var k = v - u > .25 ? ['su', 'in salita'] : v - u < -.25 ? ['giu', 'in calo'] : null;
  return (k ? '<i class="fr ' + k[0] + '" title="Temperatura ' + k[1] + '">' + icona('freccia') + '<span class="sr">' + k[1] + '</span></i>' : '') + '<b>' + (v - u >= .05 ? '+' : '') + n(v - u, 1) + '°/h</b>';
}
/* Oltre questa portata (m³/s) compare l'avviso di pericolo. */
var PIAVE_PERICOLO = 200;
/* Variazione del Piave: è stabile sotto il 5% della portata, ma almeno mezzo e al massimo 5 m³/s: in piena il 5% nasconderebbe una salita veloce. */
function piaveStabile(x, v) { return Math.abs(x) < Math.max(.5, Math.min(5, v * .05)); }
function piaveTrend(x, v) {
  if (manca(x) || manca(v)) return '--';
  if (piaveStabile(x, v)) return 'stabile';
  return '<i class="fr ' + (x > 0 ? 'su' : 'giu') + '">' + icona('freccia') + '<span class="sr">' + (x > 0 ? 'in salita' : 'in calo') + '</span></i>' + (x > 0 ? '+' : '') + con(x, 1, 'm³/s');
}
/* Ora di un momento delle ultime 24 ore: oggi o ieri alle HH:MM. */
function alle24(t, adesso) { return (iso(t) === iso(adesso) ? 'oggi' : 'ieri') + ' alle ' + ora(t); }
/* Massimo e minimo del Piave nelle ultime 24 ore, con l'ora. */
function piave24(p, adesso) {
  if (!p || manca(p.max) || manca(p.min)) return '';
  return '<br>Massimo in 24 ore: ' + con(p.max, 0, 'm³/s') + ', ' + alle24(p.maxTs, adesso) + '<br>Minimo in 24 ore: ' + con(p.min, 0, 'm³/s') + ', ' + alle24(p.minTs, adesso);
}
/* Freccia grande a destra dell'avviso, sulla tendenza dell'ultima ora: su, giù, o di lato se è stabile. */
function piaveFreccia(x, v) {
  if (manca(x) || manca(v)) return '';
  var k = piaveStabile(x, v) ? ['pari', 'stabile'] : x > 0 ? ['su', 'in salita'] : ['giu', 'in calo'];
  return '<span class="fr-grande ' + k[0] + '" title="Nell\'ultima ora: ' + k[1] + '" aria-hidden="true">' + icona('freccia') + '</span>';
}
/* Le variazioni disponibili, dalla più recente. */
function piaveTrends(pt, v) {
  return [['venti', 'negli ultimi 20 minuti'], ['ora', "nell'ultima ora"], ['dueOre', 'nelle ultime 2 ore']].filter(function (x) { return !manca(pt[x[0]]) && !manca(v); })
    .map(function (x) { return piaveTrend(pt[x[0]], v) + ' ' + x[1]; });
}
function frase(d, w) {
  if (manca(fuoriDi(d.valori))) return 'La temperatura non è disponibile in questo momento.';
  return w ? w[0] : '';
}
function disegna() {
  var muto = Date.now() - arrivato > VECCHIO * 1000;
  var fermo = !!ultimo && ultimo.ora - ultimo.ts > VECCHIO;
  var buono = ultimo && !fermo && !muto, d = buono ? ultimo : VUOTA, v = d.valori, w = prev ? tempo(prev.current.weather_code) : null;
  avvisi(fermo, muto);
  var f = fuoriDi(v);
  html($('fuori'), manca(f) ? '--' : n(f, 1) + '<span>°C</span><small>' + freccia(f, fuoriCome(d.unOraFa, v)) + '</small>');
  $('e-piave').textContent = con(v.piave, 1, 'm³/s');
  var pt = d.piaveTrend || {}, ptr = piaveTrends({ venti: pt.venti, ora: pt.ora }, v.piave);
  $('e-piave-tr').hidden = !ptr.length;
  html($('e-piave-tr'), ptr.join('<br>'));
  var z0 = prev && prev.hourly.freezing_level_height ? prev.hourly.freezing_level_height[ore(1)[0]] : null;
  $('e-neve').textContent = manca(z0) ? '--' : con(quotaNeve(z0), 0, 'm');
  $('e-umid').textContent = manca(v.umidita) ? '--' : n(v.umidita) + '%';
  $('e-pres').textContent = con(d.pressione.mare, 0, 'hPa');
  $('spiega').textContent = ultimo || fallite ? frase(d, w) : 'Aspetto la prima lettura.';

  /* scena: cambiano solo classi e stili, così le animazioni non ripartono */
  var giorno = prev ? prev.current.is_day : ultimo ? ultimo.giorno : null;
  var cielo = giorno === null ? '' : (w ? w[2] : 'astro').replace('astro', giorno ? 'sole' : 'notte');
  if ($('cielo').getAttribute('data-c') !== cielo) $('cielo').setAttribute('data-c', cielo);
  var vento = prev ? prev.current.wind_speed_10m : null;
  $('sc-albero').classList.toggle('vento', vento >= 12);
  $('sc-col').style.transform = 'scaleY(' + (manca(f) ? 0 : Math.max(.08, Math.min(1, (f + 15) / 55))) + ')';
  /* massima e minima, nelle ultime 24 ore, della temperatura mostrata qui sopra */
  var mm = (d.ultime24 || {}).fuori;
  $('sc-mm').style.display = mm ? '' : 'none';
  if (mm) { $('sc-max').textContent = n(mm.max, 1) + '°'; $('sc-min').textContent = n(mm.min, 1) + '°'; }
  $('termo').setAttribute('aria-label', 'Termometro' + (mm ? ': nelle ultime 24 ore massima ' + n(mm.max, 1) + '°, minima ' + n(mm.min, 1) + '°' : ''));
  $('sc-fiume').classList.toggle('via', manca(v.piave));
  $('sc-acqua').classList.toggle('on', !manca(v.piave));

  /* temperature */
  ['ombra', 'sole'].forEach(function (k, i) {
    var r = $('temp').children[i], o = d.oggi[k];
    r.querySelector('b').textContent = gradi(v[k]);
    r.querySelector('.sub').textContent = o ? 'Oggi tra ' + n(o.min, 1) + ' e ' + n(o.max, 1) : '--';
  });
  elenco($('confronto'), [['Fuori ieri a quest\'ora', gradi(fuoriDi(d.ieri))], ["Fuori un'ora fa", gradi(fuoriDi(d.unOraFa))]]);

  /* umidità */
  var u = v.umidita;
  $('umid').textContent = manca(u) ? '--' : n(u) + '%';
  $('arco').style.opacity = u > 0 ? 1 : 0;
  $('arco').style.strokeDashoffset = 427.26 * (1 - (manca(u) ? 0 : u / 100));
  $('u-stato').textContent = manca(u) ? '--' : u >= 85 ? 'Aria molto umida' : u >= 65 ? 'Aria umida' : u >= 35 ? 'Aria gradevole' : 'Aria secca';
  $('u-spiega').textContent = d.oggi.umidita ? 'Oggi tra ' + n(d.oggi.umidita.min) + ' e ' + n(d.oggi.umidita.max) + '%.' + (u >= 85 ? ' Il bucato steso fuori si asciuga poco.' : '') : '';

  /* Piave */
  $('p-stato').textContent = piaveStato(v.piave);
  $('p-val').textContent = con(v.piave, 1, 'm³/s');
  var po = d.oggi.piave, p24 = (d.ultime24 || {}).piave;
  var mm24 = function (k) { return p24 && !manca(p24[k]) ? con(p24[k], 1, 'm³/s') + ', ' + alle24(p24[k + 'Ts'], d.ora) : '--'; };
  elenco($('p-dati'), [['Negli ultimi 20 minuti', piaveTrend(pt.venti, v.piave)], ["Nell'ultima ora", piaveTrend(pt.ora, v.piave)], ['Nelle ultime 2 ore', piaveTrend(pt.dueOre, v.piave)], ['Massimo nelle ultime 24 ore', mm24('max')], ['Minimo nelle ultime 24 ore', mm24('min')], ['Oggi', po && !manca(v.piave) ? 'tra ' + n(po.min, 1) + ' e ' + con(po.max, 1, 'm³/s') : '--'], ["Ieri a quest'ora", con(d.ieri && d.ieri.piave, 1, 'm³/s')]]);

  /* pressione */
  var p = d.pressione, t3 = p.treOre;
  $('pr-testo').textContent = manca(p.mare) ? 'La pressione non è disponibile in questo momento.' : con(p.mare, 0, 'hPa') + (manca(t3) ? '.' :
    t3 <= -1.5 ? ', in forte calo: il tempo può peggiorare presto.' : t3 <= -.5 ? ', in calo: il tempo tende a peggiorare.' : t3 >= .5 ? ', in salita: il tempo tende a migliorare.' : ', stabile nelle ultime 3 ore.');

  pioggia(); nuvole(); cinque();

  /* prossime ore */
  var i12 = ore(12), a12 = oreAcqua(12), h = prev && prev.hourly, g = prev && prev.daily, oggi = iso(adessoTs()), k0 = g ? g.time.map(iso).indexOf(oggi) : -1;
  var mm = a12.length ? a12.reduce(function (a, i) { return a + (h.precipitation[i] || 0); }, 0) : null;
  var pr = massimo(a12.map(function (i) { return h.precipitation_probability[i]; }));
  var ve = massimo(i12.map(function (i) { return h.wind_speed_10m[i]; }));
  riquadri($('prossime'), [
    ['Pioggia in 12 ore', con(mm, 1, 'mm'), manca(pr) ? '' : 'probabilità ' + n(pr) + '%', 'previsioni:g-ppiog'],
    ['Vento in 12 ore', con(ve, 0, 'km/h'), manca(ve) ? '' : forzaVento(ve), 'previsioni:g-pvento'],
    ['Alba', k0 < 0 ? '--' : ora(g.sunrise[k0])], ['Tramonto', k0 < 0 ? '--' : ora(g.sunset[k0])]
  ]);
  elenco($('i-tec'), [
    ['Ultima lettura ricevuta', ultimo ? quando(ultimo.ts, ultimo.ora) : '--'],
    ['Ultima lettura della pressione', ultimo && ultimo.pressione.ts ? quando(ultimo.pressione.ts, ultimo.ora) : '--'],
    ['Ultima misura del fiume', ultimo && ultimo.piaveTs ? quando(ultimo.piaveTs, ultimo.ora) : '--'],
    ['Previsioni aggiornate', prevTs ? quando(prevTs / 1000, Date.now() / 1000) : '--'],
    ['Pressione alla stazione', con(p.valore, 1, 'hPa')], ['Pressione al livello del mare', con(p.mare, 1, 'hPa')],
    ['Aggiornamento', 'ogni 15 secondi'], ['Dati del fiume', 'ARPA Veneto'], ['Previsioni', 'Open-Meteo']
  ]);
}

function avvisi(fermo, muto) {
  var a = [], st = ['ok', 'In diretta', false], u = ultimo;
  if (!u && !fallite) st = ['attesa', 'Mi collego…', false];
  if (fallite > 1 || (fallite && !u)) {
    st = ['nuvola-no', 'Non collegato', false];
    a.push(['nuvola-no', 'Non riesco a ricevere i dati', 'Controlla la connessione a internet: riprovo da solo ogni pochi secondi.' + (u && !muto ? ' I numeri qui sotto sono delle ' + ora(u.ora) + '.' : ''), false]);
  } else if (fermo) {
    st = ['avviso', 'Dati fermi', true];
    a.push(['avviso', 'La stazione non manda dati', "L'ultimo dato è arrivato " + quando(u.ts, u.ora) + '. Controlla che la centralina di casa sia accesa e che la connessione funzioni.', true]);
  } else if (u) {
    /* Se ne manca uno solo si usa l'altro, senza avviso. */
    var fu = fuoriDi(u.valori);
    if (manca(fu)) {
      st = ['avviso', 'Dati parziali', true];
      a.push(['avviso', 'I termometri non rispondono', 'Mancano sia quello all\'ombra sia quello al sole. Controlla che le batterie dei sensori siano cariche.', true]);
    }
    if (!manca(fu) && fu <= 1) a.push(['info', 'Possibile ghiaccio', 'Fuori ci sono ' + gradi(fu) + ': attenzione su strade, scale e vialetti.', false]);
    var pv = u.valori.piave, pt = u.piaveTrend || {};
    if (pv > PIAVE_PERICOLO) a.push(['avviso', 'Piave in piena: ' + con(pv, 0, 'm³/s'), (u.piaveTs ? 'Misurato ' + quando(u.piaveTs, u.ora) + '<br>' : '') +
      (piaveTrends(pt, pv).join('<br>') || 'Tendenza non disponibile.') + piave24((u.ultime24 || {}).piave, u.ora), true, piaveFreccia(pt.ora, pv) +
      '<button class="tondino av-grafico" type="button" data-vai="storico:g-piave" aria-label="Grafico del Piave nelle ultime 24 ore" title="Grafico delle ultime 24 ore">' + icona('storico') + '</button>']);
  }
  html($('avvisi'), a.map(function (x) { return '<div class="avviso' + (x[3] ? ' guasto' : '') + '">' + icona(x[0]) + '<div><b>' + x[1] + '</b>' + x[2] + '</div>' + (x[4] || '') + '</div>'; }).join(''));
  html($('stato'), icona(st[0]) + '<span>' + st[1] + '</span>');
  $('stato').classList.toggle('guasto', st[2]);
}

/* ---------- Grafici ---------- */
function scala(lo, hi, passoMin) {
  if (!(hi > lo)) { hi = lo + 1; }
  var g = Math.pow(10, Math.floor(Math.log10((hi - lo) / 4))), giu, su;
  var p = [1, 2, 2.5, 5, 10, 20].map(function (x) { return Math.max(x * g, passoMin || 0); }).filter(function (x) {
    giu = Math.floor(lo / x + 1e-9); su = Math.ceil(hi / x - 1e-9); return su - giu <= 5;
  })[0];
  giu = Math.floor(lo / p + 1e-9); su = Math.ceil(hi / p - 1e-9); if (su === giu) su++;
  var t = []; for (var i = giu; i <= su; i++) t.push(i * p);
  var dec = 0; while (dec < 3 && Math.abs(p * Math.pow(10, dec) - Math.round(p * Math.pow(10, dec))) > 1e-6) dec++;
  return { t: t, min: giu * p, max: su * p, dec: dec };
}
var tutti = [];
/* o: tipo 'barre'|'linee'|'banda' (righe v: [massima, media, minima]), 'fasce' (v: percentuali, una riga per serie), basso: grafico meno alto, serie [{nome, colore}], righe [{t, v: []}], unita, valore(v), titolo(i), tacche(W), extra(i), min, max, vuoto, descr */
/* Massimo e minimo della prima serie: [massimo, minimo], uno solo se coincidono. */
function estremi(righe) {
  var a = null, b = null;
  righe.forEach(function (r, i) {
    var v = r.v[0]; if (manca(v)) return;
    if (!a || v > a.v) a = { i: i, v: v };
    if (!b || v < b.v) b = { i: i, v: v };
  });
  return !a ? [] : a.v === b.v ? [a] : [a, b];
}
function Grafico(id) {
  var box = $(id), g = { o: null }, sel = -1, geo = null, largo = 0;
  function costruisci() {
    var o = g.o; if (!o || !box.offsetWidth) return;
    sel = -1;
    if (!o.righe.some(function (r) { return r.v.some(function (v) { return !manca(v); }); })) {
      box.innerHTML = '<div class="vuoto' + (o.basso ? ' basso' : '') + '">' + o.vuoto + '</div>'; return;
    }
    var W = box.clientWidth, H = o.basso ? 160 : 220, L = o.tipo === 'fasce' ? 48 : 40, R = 8, T = 18, B = 24, pw = W - L - R, ph = H - T - B;
    var tutte = []; o.righe.forEach(function (r) { r.v.forEach(function (v) { if (!manca(v)) tutte.push(v); }); });
    var lo = o.tipo === 'barre' ? 0 : manca(o.min) ? Math.min.apply(null, tutte) : o.min;
    var hi = Math.max(manca(o.max) ? Math.max.apply(null, tutte) : o.max, o.minimo || -Infinity);
    var sc = scala(lo, hi, o.passoMin);
    var y = function (v) { return T + ph - (v - sc.min) / (sc.max - sc.min) * ph; }, s = '', xs;
    if (o.tipo !== 'fasce') sc.t.forEach(function (t) {
      s += '<path class="g-linea" d="M' + L + ' ' + y(t).toFixed(1) + 'H' + (W - R) + '"/><text x="' + (L - 6) + '" y="' + (y(t) + 4).toFixed(1) + '" text-anchor="end">' + n(t, sc.dec) + '</text>';
    });
    if (o.unita) s += '<text x="' + (L - 6) + '" y="8" text-anchor="end">' + o.unita + '</text>';
    if (o.tipo !== 'linee') {
      var passo = pw / o.righe.length, bw = Math.min(24, Math.max(3, passo - Math.max(2, passo * .25)));
      xs = o.righe.map(function (r, i) { return L + passo * (i + .5); });
      if (o.tipo === 'banda') o.righe.forEach(function (r, i) {
        if (manca(r.v[0])) return;
        var a = y(r.v[0]), h = Math.max(4, y(r.v[2]) - a), m = y(r.v[1]);
        s += '<rect x="' + (xs[i] - bw / 2).toFixed(1) + '" y="' + a.toFixed(1) + '" width="' + bw.toFixed(1) + '" height="' + h.toFixed(1) + '" rx="' + Math.min(4, bw / 2).toFixed(1) + '" fill="' + o.serie[0].colore + '"/>' +
          '<path d="M' + (xs[i] - bw / 2).toFixed(1) + ' ' + m.toFixed(1) + 'h' + bw.toFixed(1) + '" stroke="var(--card)" stroke-width="2"/>';
      });
      else if (o.tipo === 'fasce') o.serie.forEach(function (se, k) {
        var al = ph / o.serie.length, y0 = T + al * k;
        s += '<text x="' + (L - 6) + '" y="' + (y0 + al / 2 + 3).toFixed(1) + '" text-anchor="end">' + se.nome + '</text><rect x="' + L + '" y="' + y0.toFixed(1) + '" width="' + pw + '" height="' + (al - 4).toFixed(1) + '" fill="var(--sup)"/>';
        o.righe.forEach(function (r, i) {
          if (r.v[k] > 0) s += '<rect x="' + (L + passo * i).toFixed(1) + '" y="' + y0.toFixed(1) + '" width="' + passo.toFixed(1) + '" height="' + (al - 4).toFixed(1) + '" fill="' + se.colore + '" fill-opacity="' + (r.v[k] / 100).toFixed(2) + '"/>';
        });
      });
      else o.righe.forEach(function (r, i) {
        var base = 0, x = xs[i] - bw / 2;
        var vis = r.v.map(function (v, k) { return [v || 0, k]; }).filter(function (a) { return a[0] / sc.max * ph >= .6; });
        vis.forEach(function (a, k) {
          var y0 = y(base), y1 = y(base + a[0]);
          base += a[0];
          if (k) y0 -= Math.min(2, (y0 - y1) / 2);   /* 2 px di stacco tra i segmenti */
          var q = k === vis.length - 1 ? Math.min(4, bw / 2, y0 - y1) : 0, Q = q.toFixed(1);
          s += '<path fill="' + o.serie[a[1]].colore + '" d="M' + x.toFixed(1) + ' ' + y0.toFixed(1) + 'V' + (y1 + q).toFixed(1) +
            (q ? 'q0 -' + Q + ' ' + Q + ' -' + Q : '') + 'h' + (bw - 2 * q).toFixed(1) +
            (q ? 'q' + Q + ' 0 ' + Q + ' ' + Q : '') + 'V' + y0.toFixed(1) + 'z"/>';
        });
      });
    } else {
      xs = o.righe.map(function (r) { return L + (r.t - o.da) / (o.a - o.da) * pw; });
      o.serie.forEach(function (se, k) {
        var dd = '', su = false;
        o.righe.forEach(function (r, i) {
          if (manca(r.v[k])) { su = false; return; }
          dd += (su ? 'L' : 'M') + xs[i].toFixed(1) + ' ' + y(r.v[k]).toFixed(1); su = true;
        });
        s += '<path fill="none" stroke="' + se.colore + '" stroke-width="2" stroke-linejoin="round" stroke-linecap="round" d="' + dd + '"/>';
      });
      if (o.segna) estremi(o.righe).forEach(function (e, j) {
        var x = xs[e.i], cy = y(e.v), ty = j && cy + 18 < T + ph ? cy + 18 : cy - 9;   /* il massimo sopra, il minimo sotto se c'è posto */
        s += '<circle cx="' + x.toFixed(1) + '" cy="' + cy.toFixed(1) + '" r="4" fill="' + o.serie[0].colore + '" stroke="var(--card)" stroke-width="2"/>' +
          '<text class="g-segno" x="' + Math.max(L + 48, Math.min(W - R - 48, x)).toFixed(1) + '" y="' + ty.toFixed(1) + '" text-anchor="middle">' + (j ? 'min ' : 'max ') + n(e.v) + ' · ' + ora(o.righe[e.i].t) + '</text>';
      });
    }
    o.tacche(W).forEach(function (t) {
      var x = o.tipo !== 'linee' ? xs[t[0]] : L + (t[0] - o.da) / (o.a - o.da) * pw;
      s += '<text x="' + x.toFixed(1) + '" y="' + (H - 6) + '" text-anchor="' + (x + t[1].length * 3.5 > W ? 'end' : 'middle') + '">' + t[1] + '</text>';
    });
    var leg = o.serie.length > 1 && o.tipo !== 'banda' && o.tipo !== 'fasce' ? '<div class="legenda">' + o.serie.map(function (x) { return '<span><i class="' + (o.tipo === 'barre' ? '' : 'tratto') + '" style="background:' + x.colore + '"></i>' + x.nome + '</span>'; }).join('') + '</div>' : '';
    box.innerHTML = leg + '<div class="grafico' + (o.basso ? ' basso' : '') + '" tabindex="0" role="img" aria-label="' + o.descr + ' Usa le frecce per leggere i valori."><svg viewBox="0 0 ' + W + ' ' + H + '" aria-hidden="true">' + s + '<g class="mira"></g></svg><div class="fumetto" hidden></div></div><div class="sr" aria-live="polite"></div>';
    geo = { W: W, T: T, b: T + ph, xs: xs, y: y };
    var area = box.querySelector('.grafico');
    var muovi = function (e) {
      var x = e.clientX - area.getBoundingClientRect().left, m = 0;
      xs.forEach(function (v, i) { if (Math.abs(v - x) < Math.abs(xs[m] - x)) m = i; });
      mostra(m, false);
    };
    area.addEventListener('pointermove', muovi); area.addEventListener('pointerdown', muovi);
    area.addEventListener('pointerleave', function (e) { if (e.pointerType === 'mouse') mostra(-1); });
    area.addEventListener('blur', function () { mostra(-1); });
    area.addEventListener('keydown', function (e) {
      var k = { ArrowRight: 1, ArrowLeft: -1 }[e.key];
      if (e.key === 'Escape') mostra(-1);
      if (k) { e.preventDefault(); mostra(Math.max(0, Math.min(xs.length - 1, sel < 0 ? (k > 0 ? 0 : xs.length - 1) : sel + k)), true); }
    });
  }
  function mostra(i, voce) {
    var o = g.o, f = box.querySelector('.fumetto'), m = box.querySelector('.mira');
    if (!f || i === sel) return;
    sel = i;
    if (i < 0) { f.hidden = true; m.innerHTML = ''; return; }
    var r = o.righe[i], x = geo.xs[i], nessuno = r.v.every(manca);
    m.innerHTML = '<path class="g-mirino" d="M' + x.toFixed(1) + ' ' + geo.T + 'V' + geo.b + '"/>' + (o.tipo !== 'linee' ? '' : r.v.map(function (v, k) {
      return manca(v) ? '' : '<circle cx="' + x.toFixed(1) + '" cy="' + geo.y(v).toFixed(1) + '" r="5" fill="' + o.serie[k].colore + '" stroke="var(--card)" stroke-width="2"/>';
    }).join(''));
    f.innerHTML = '<b>' + o.titolo(i) + '</b>' + (nessuno ? '<div>Nessun dato</div>' : o.serie.map(function (se, k) {
      return '<div><i style="background:' + se.colore + '"></i><span>' + se.nome + '</span><span>' + o.valore(r.v[k]) + '</span></div>';
    }).join('') + (o.extra && o.extra(i) ? '<div><span>' + o.extra(i)[0] + '</span><span>' + o.extra(i)[1] + '</span></div>' : ''));
    f.hidden = false;
    var w = f.offsetWidth, sx = x + 12 + w > geo.W ? x - 12 - w : x + 12;
    f.style.left = Math.max(0, Math.min(geo.W - w, sx)) + 'px';
    if (voce) box.querySelector('[aria-live]').textContent = f.innerText.replace(/\n+/g, ' ');
  }
  g.dati = function (o) {
    var f = JSON.stringify(o); if (f === g.f) return;   /* nessun ridisegno se non cambia nulla */
    g.f = f; g.o = o; costruisci();
  };
  g.misura = function () { if (box.offsetWidth && box.offsetWidth !== largo) { largo = box.offsetWidth; costruisci(); } };
  if (window.ResizeObserver) new ResizeObserver(g.misura).observe(box); else window.addEventListener('resize', g.misura);
  tutti.push(g);
  return g;
}
var gTemp = Grafico('g-temp'), gUmid = Grafico('g-umid'), gPiave = Grafico('g-piave'), gPres = Grafico('g-pres'), gPT = Grafico('g-ptemp'), gPP = Grafico('g-ppiog'), gPV = Grafico('g-pvento'),
  gPiog = Grafico('g-pioggia'), gGT = Grafico('g-gt'), gGP = Grafico('g-gp'), gGN = Grafico('g-gn'), gGV = Grafico('g-gv'), gZero = Grafico('g-zero'), gNuv = Grafico('g-nuvole');
var C = { ombra: 'var(--rete)', sole: 'var(--sole)', altro: 'var(--primary)' };

/* ---------- Storico ---------- */
/* '24h' sono le ultime 24 ore: la scelta predefinita, sempre aggiornata, senza frecce. */
var per = { tipo: '24h', rif: iso(Date.now() / 1000) }, giro = 0, storico = null, seguiOggi = true;
function oggiIso() { return iso(ultimo ? ultimo.ora : Date.now() / 1000); }
var LUNG = { '24h': 10, giorno: 10, mese: 7, anno: 4 };
function sposta(k) {
  var p = per.rif.split('-').map(Number), d = new Date(Date.UTC(p[0], per.tipo === 'anno' ? 0 : p[1] - 1, per.tipo === 'giorno' ? p[2] : 1));
  if (per.tipo === 'giorno') d.setUTCDate(d.getUTCDate() + k);
  else if (per.tipo === 'mese') d.setUTCMonth(d.getUTCMonth() + k);
  else d.setUTCFullYear(d.getUTCFullYear() + k);
  return d.toISOString().slice(0, 10);
}
function chiave(x) { return x.slice(0, LUNG[per.tipo]); }
function nomePeriodo() {
  var p = per.rif.split('-').map(Number);
  if (per.tipo === 'anno') return String(p[0]);
  if (per.tipo === 'mese') return MESI[p[1] - 1] + ' ' + p[0];
  if (per.tipo === '24h') return 'Ultime 24 ore';
  if (per.rif === oggiIso()) return 'Oggi';
  return new Intl.DateTimeFormat('it-IT', { weekday: 'short', day: 'numeric', month: 'long', year: 'numeric', timeZone: 'UTC' }).format(Date.UTC(p[0], p[1] - 1, p[2]));
}
function comandi() {
  html($('per-tipo'), [['24h', '24 ore'], ['giorno', 'Giorno'], ['mese', 'Mese'], ['anno', 'Anno']].map(function (t) {
    return '<button type="button" data-v="' + t[0] + '" aria-pressed="' + (per.tipo === t[0]) + '">' + icona('spunta') + t[1] + '</button>';
  }).join(''));
  if ($('per-nome').textContent !== nomePeriodo()) $('per-nome').textContent = nomePeriodo();
  $('per-dopo').disabled = chiave(per.rif) >= chiave(oggiIso());
  $('per-prima').disabled = per.tipo === '24h' || !!(storico && storico.primo && chiave(per.rif) <= chiave(storico.primo));
}
function caricaStorico(zitto) {
  if (seguiOggi) per.rif = oggiIso();
  comandi();
  var io = ++giro, tipo = per.tipo, k = chiave(per.rif);
  if (!zitto) $('s-storico').classList.add('carico');
  chiedi(tipo === '24h' ? 'ore24=1' : tipo + '=' + k).then(function (r) {
    if (io !== giro) return;
    storico = r; mostraStorico(r, tipo, k);
  }, function () {
    if (io === giro && !zitto) mostraStorico(null, tipo, k);
  }).then(function () { if (io === giro) { $('s-storico').classList.remove('carico'); comandi(); if (!zitto) arriva(true); } });
}
function tabella(id, intest, righe) {
  $(id).hidden = !righe.length;
  html($(id).lastElementChild, righe.length ? '<table><thead><tr>' + intest.map(function (h) { return '<th scope="col">' + h + '</th>'; }).join('') + '</tr></thead><tbody>' +
    righe.map(function (r) { return '<tr><th scope="row">' + r[0] + '</th>' + r.slice(1).map(function (v) { return '<td>' + v + '</td>'; }).join('') + '</tr>'; }).join('') + '</tbody></table>' : '');
}
function mostraStorico(r, tipo, k) {
  var t = r ? r.totale : {}, p = k.split('-').map(Number), o = t.ombra, voci = r && r.voci || [];
  var niente = r ? 'Non ci sono dati per questo periodo.' : 'Non riesco a caricare i dati. Controlla la connessione e riprova.';
  var momento = function (ts) { return tipo === '24h' ? (iso(ts) === oggiIso() ? 'oggi' : 'ieri') + ' alle ' + ora(ts) : tipo === 'giorno' ? 'alle ' + ora(ts) : dataOraF.format(ts * 1000); };
  riquadri($('st-tot'), [
    ['Minima fuori', gradi(o && o.min), o ? momento(o.minTs) : '', 'storico:g-temp'], ['Massima fuori', gradi(o && o.max), o ? momento(o.maxTs) : '', 'storico:g-temp'],
    ['Media fuori', gradi(o && o.media), '', 'storico:g-temp'], ['Umidità media', t.umidita ? n(t.umidita.media) + '%' : '--', '', 'storico:g-umid']
  ]);
  $('st-nota').hidden = !(r && r.altroSensore);
  $('st-nota').textContent = 'Dal 28 novembre 2025 al 4 luglio 2026 la temperatura fuori viene da un altro sensore esterno e l\'umidità non è disponibile.';

  var nome = function (v) { return tipo === 'mese' ? v + ' ' + MESI[p[1] - 1] : MESI[v - 1] + ' ' + p[0]; };
  var breve = function (v) { return tipo === 'mese' ? String(v) : MESI[v - 1].slice(0, 3); };
  var ogni = { '24h': 'Nelle ultime 24 ore', giorno: 'Durante il giorno', mese: 'Media di ogni giorno', anno: 'Media di ogni mese' }[tipo];
  $('st-u-sub').textContent = $('st-p-sub').textContent = ogni;

  if (tipo === 'giorno' || tipo === '24h') {
    var linea = function (cols, x) {
      return Object.assign({
        tipo: 'linee', k: k, da: r ? r.da : 0, a: r ? r.a : 1, vuoto: niente,
        righe: (r ? r.curva : []).map(function (q) { return { t: q[0], v: cols.map(function (c) { return q[c]; }) }; }),
        /* ogni 3 o 6 ore piene: nel giorno partono dalla mezzanotte, nelle 24 ore dalla prima ora piena */
        tacche: function (W) {
          var a = [], k = W < 420 ? 6 : 3, t = Math.ceil(r.da / 3600) * 3600;
          while (parseInt(ora(t), 10) % k) t += 3600;
          for (; t < r.a - 900; t += k * 3600) a.push([t, String(parseInt(ora(t), 10))]);
          return a;
        },
        titolo: function (i) { return 'Ore ' + ora(r.curva[i][0]); }
      }, x);
    };
    $('st-t-sub').textContent = ogni;
    gTemp.dati(linea([1, 2], { unita: '°C', valore: gradi, descr: tipo === '24h' ? 'Temperature delle ultime 24 ore.' : 'Temperature della giornata.', serie: [{ nome: 'Ombra', colore: C.ombra }, { nome: 'Sole', colore: C.sole }] }));
    gUmid.dati(linea([4], { unita: '%', min: 0, max: 100, valore: function (v) { return manca(v) ? '--' : n(v) + '%'; }, descr: tipo === '24h' ? 'Umidità delle ultime 24 ore.' : 'Umidità della giornata.', serie: [{ nome: 'Umidità', colore: C.altro }] }));
    var pe = estremi((r ? r.curva : []).map(function (q) { return { t: q[0], v: [q[5]] }; }));
    gPiave.dati(linea([5], { segna: true, unita: 'm³/s', min: 0, valore: function (v) { return con(v, 1, 'm³/s'); },
      descr: (tipo === '24h' ? 'Portata del Piave nelle ultime 24 ore.' : 'Portata del Piave nella giornata.') + pe.map(function (e, j) { return (j ? ' Minimo ' : ' Massimo ') + con(e.v, 0, 'm³/s') + ' ' + momento(r.curva[e.i][0]) + '.'; }).join(''), serie: [{ nome: 'Piave', colore: C.altro }] }));
    tabella('t-temp', [], []);
    return;
  }
  $('st-t-sub').textContent = (tipo === 'mese' ? 'Giorno per giorno' : 'Mese per mese') + ', fuori: dalla minima alla massima, con la media segnata';
  var tacche = function (W) {
    return voci.map(function (v, i) { return [i, tipo === 'anno' ? (W < 420 ? MESI[v.k - 1][0].toUpperCase() : MESI[v.k - 1].slice(0, 3)) : String(v.k)]; })
      .filter(function (x, i) { return tipo === 'anno' || i === 0 || (i + 1) % 5 === 0; });
  };
  var base = { k: k, vuoto: niente, tacche: tacche, titolo: function (i) { return nome(voci[i].k); } };
  var medie = function (c, x) {
    return Object.assign({ tipo: 'linee', da: -.5, a: voci.length - .5 }, base, { righe: voci.map(function (v, i) { return { t: i, v: [v[c] && v[c].media] }; }) }, x);
  };
  gTemp.dati(Object.assign({}, base, {
    tipo: 'banda', unita: '°C', valore: gradi, descr: 'Temperatura fuori: minima, media e massima.',
    serie: [{ nome: 'Massima', colore: C.ombra }, { nome: 'Media', colore: C.ombra }, { nome: 'Minima', colore: C.ombra }],
    righe: voci.map(function (v) { return { v: v.ombra ? [v.ombra.max, v.ombra.media, v.ombra.min] : [null, null, null] }; })
  }));
  gUmid.dati(medie('umidita', { unita: '%', min: 0, max: 100, valore: function (v) { return manca(v) ? '--' : n(v) + '%'; }, descr: 'Umidità media.', serie: [{ nome: 'Umidità', colore: C.altro }] }));
  gPiave.dati(medie('piave', { unita: 'm³/s', min: 0, valore: function (v) { return con(v, 1, 'm³/s'); }, descr: 'Portata media del Piave.', serie: [{ nome: 'Piave', colore: C.altro }] }));
  tabella('t-temp', ['', 'Minima', 'Media', 'Massima'], voci.filter(function (v) { return v.ombra; }).map(function (v) { return [breve(v.k), n(v.ombra.min, 1) + '°', n(v.ombra.media, 1) + '°', n(v.ombra.max, 1) + '°']; }));
}
$('per-tipo').addEventListener('click', function (e) {
  var b = e.target.closest('button'); if (!b || b.dataset.v === per.tipo) return;
  per.tipo = b.dataset.v; if (per.tipo === '24h') per.rif = oggiIso();
  seguiOggi = chiave(per.rif) >= chiave(oggiIso());
  caricaStorico();
  $('per-tipo').querySelector('[aria-pressed="true"]').focus();
});
[['per-prima', -1], ['per-dopo', 1]].forEach(function (x) {
  $(x[0]).addEventListener('click', function () {
    per.rif = sposta(x[1]); if (per.rif > oggiIso()) per.rif = oggiIso();
    seguiOggi = chiave(per.rif) >= chiave(oggiIso()); caricaStorico();
  });
});

function caricaPressione() {
  chiedi('pressione=1').catch(function () { return null; }).then(function (r) {
    if (!r && gPres.o && gPres.o.righe.length) return;
    gPres.dati({
      tipo: 'linee', unita: 'hPa', passoMin: 1, da: r ? r.da : 0, a: r ? r.a : 1, descr: "Pressione dell'aria nelle ultime 24 ore.",
      vuoto: r ? 'Il barometro non ha mandato dati nelle ultime 24 ore.' : 'Non riesco a caricare i dati. Controlla la connessione e riprova.',
      serie: [{ nome: 'Pressione', colore: C.altro }],
      righe: (r ? r.curva : []).map(function (x) { return { t: x[0], v: [x[1]] }; }),
      tacche: function (W) { var o = [], p = (W < 420 ? 6 : 3) * 3600; for (var t = Math.ceil(r.da / p) * p; t < r.a; t += p) o.push([t, ora(t)]); return o; },
      valore: function (v) { return con(v, 1, 'hPa'); }, titolo: function (i) { return 'Ore ' + ora(r.curva[i][0]); }
    });
  });
}

/* ---------- Impostazioni ---------- */
function impostazioni() {
  var t = memoria.leggi('tema') || 'auto';
  html($('tema'), [['auto', 'Automatico'], ['light', 'Chiaro'], ['dark', 'Scuro']].map(function (x) {
    return '<button type="button" data-v="' + x[0] + '" aria-pressed="' + (t === x[0]) + '">' + icona('spunta') + x[1] + '</button>';
  }).join(''));
  $('anim').setAttribute('aria-checked', String(memoria.leggi('animazioni') !== 'no'));
}
$('tema').addEventListener('click', function (e) {
  var b = e.target.closest('button'); if (!b) return;
  memoria.scrivi('tema', b.dataset.v); window.applicaTema(); impostazioni();
  $('tema').querySelector('[aria-pressed="true"]').focus();
});
$('anim').addEventListener('click', function () {
  var si = this.getAttribute('aria-checked') !== 'true';
  memoria.scrivi('animazioni', si ? null : 'no');
  document.documentElement.classList.toggle('ferme', !si); this.setAttribute('aria-checked', String(si));
});
/* ---------- Sezioni e ciclo ---------- */
var SEZ = { adesso: 'Stazione meteo Cesana', previsioni: 'Previsioni', storico: 'Storico', impostazioni: 'Impostazioni' }, sez = '';
function vai() {
  var s = location.hash.slice(1); if (!Object.prototype.hasOwnProperty.call(SEZ, s)) s = 'adesso';
  if (s === sez) return;
  sez = s;
  Object.keys(SEZ).forEach(function (k) {
    $('s-' + k).hidden = k !== s;
    var a = document.querySelector('.nav a[href="#' + k + '"]');
    if (!a) return; /* Storico non ha un tasto nel menu */
    if (k === s) a.setAttribute('aria-current', 'page'); else a.removeAttribute('aria-current');
  });
  $('titolo').textContent = SEZ[s];
  document.title = s === 'adesso' ? SEZ[s] : SEZ[s] + ' · Stazione meteo Cesana';
  window.scrollTo(0, 0);
  if (s === 'storico') caricaStorico();
  if (s === 'adesso') caricaPressione();
  tutti.forEach(function (g) { g.misura(); });
  arriva(s !== 'storico');
}
/* Un dato toccato porta al suo grafico. Lo storico si riempie dopo la risposta
   del server: si scorre subito e di nuovo a dati arrivati, se nessuno ha mosso la pagina. */
var meta = null, fermoA = null;
function arriva(fine) {
  if (!meta) return;
  if (fermoA === null || Math.abs(window.scrollY - fermoA) < 2) {
    var b = $(meta), a = b.querySelector('.grafico');
    b.closest('.card').scrollIntoView({ block: 'start' });
    if (a) a.focus({ preventScroll: true });
    fermoA = window.scrollY;
  }
  if (fine) meta = fermoA = null;
}
$('s-adesso').parentNode.addEventListener('click', function (e) {
  var b = e.target.closest('[data-vai]'); if (!b) return;
  var x = b.dataset.vai.split(':');
  meta = x[1]; fermoA = null;
  if (x[0] === 'storico') { per.tipo = '24h'; seguiOggi = true; }
  if (x[0] === sez) { if (sez === 'storico') caricaStorico(); else arriva(true); return; }
  location.hash = x[0];
});
var timer = null, lento = 0, chieste = 0, inCorso = false;
function ciclo() {
  clearTimeout(timer);
  if (document.hidden || inCorso) return;
  inCorso = true;
  chiedi('').then(function (d) { ultimo = d; arrivato = Date.now(); fallite = 0; }, function () { fallite++; }).then(function () {
    inCorso = false;
    timer = setTimeout(ciclo, OGNI);
    disegna();
    if (Date.now() - lento > 300000 && !fallite) {
      if (lento && sez === 'storico' && seguiOggi) caricaStorico(true);
      if (lento && sez === 'adesso') caricaPressione();
      lento = Date.now();
    }
    /* previsioni ogni 15 minuti, dopo un errore ogni minuto */
    if (Date.now() - chieste > (prevErr ? 60000 : 900000)) { chieste = Date.now(); caricaPrevisioni(); }
  });
}
/* Questa pagina è la home: la casa, toccata in "Adesso", torna solo in cima. */
document.querySelector('.nav a[href="#adesso"]').addEventListener('click', function (e) {
  if (sez !== 'adesso' || e.ctrlKey || e.metaKey || e.shiftKey) return;
  e.preventDefault();
  window.scrollTo(0, 0);
});
window.addEventListener('hashchange', vai);
document.addEventListener('visibilitychange', function () { if (!document.hidden) ciclo(); });
window.addEventListener('online', ciclo);
impostazioni(); comandi(); vai(); disegna(); previsioni(); ciclo();
})();
</script>
<script src="visite.js?v=2" defer></script>
</body>
</html>
