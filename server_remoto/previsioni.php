<?php
declare(strict_types=1);

/**
 * Previsioni 7 giorni (Open-Meteo).
 *
 * Deliberately a static page: every number here belongs to the forecast model,
 * none of it to our station, so there is nothing to read from MySQL or from the
 * /dev/shm snapshot. The browser talks to api.open-meteo.com directly, exactly
 * like the "Pioggia Prevista" card on the dashboard -- one page view costs this
 * server nothing beyond serving the HTML.
 *
 * Resolutions used are the ones the API actually publishes:
 *   hourly -> up to 16 days, here 7 (temperature, pioggia, probabilita', vento,
 *             nuvolosita' totale + strati basse/medie/alte, on a second chart)
 *   daily  -> the same 7 days aggregated (min/max, mm, probabilita', alba/tramonto)
 * The 15-minute grid is nowcast-only and stays on the dashboard card.
 */

date_default_timezone_set('Europe/Rome');
?>
<!doctype html>
<html lang="it" data-bs-theme="light">

<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Previsioni 7 giorni - Cesana</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;600;800&display=swap" rel="stylesheet">
  <style>
    /* Same palette as the dashboard (index.php), so arriving here from the
       "Pioggia Prevista" card does not feel like a different site. */
    :root {
      --bg-color: #f0f2f5;
      --card-bg: #ffffff;
      --text-main: #1f2937;
      --text-muted: #6b7280;
      --text-faint: #9ca3af;
      --border: #e5e7eb;
      --accent-blue: #3b82f6;
      --accent-red: #ef4444;
      --accent-teal: #14b8a6;
      --accent-orange: #f59e0b;
      --shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.1);
    }

    body {
      background-color: var(--bg-color);
      font-family: 'Inter', 'Segoe UI', Roboto, Helvetica, Arial, sans-serif;
      color: var(--text-main);
      margin: 0;
      padding: 10px 10px 20px;
    }

    .home-btn {
      position: fixed;
      top: 15px;
      right: 20px;
      z-index: 1000;
      background-color: rgba(255, 255, 255, 0.9);
      backdrop-filter: blur(4px);
      border: 1px solid var(--border);
      color: var(--text-main);
      border-radius: 50px;
      padding: 8px 16px;
      font-size: 0.9rem;
      text-decoration: none;
      box-shadow: var(--shadow);
      transition: all 0.3s ease;
    }

    .home-btn:hover {
      background-color: var(--accent-blue);
      border-color: var(--accent-blue);
      color: #fff;
      transform: translateY(-2px);
    }

    h1 {
      font-size: 1.15rem;
      font-weight: 800;
      margin: 6px 0 2px;
    }

    .subtitle {
      font-size: 0.78rem;
      color: var(--text-muted);
      margin-bottom: 14px;
    }

    /* One tile per forecast day; clicking one zooms the chart to that day. */
    .day-strip {
      display: grid;
      grid-template-columns: repeat(auto-fit, minmax(110px, 1fr));
      gap: 8px;
      margin-bottom: 14px;
    }

    .day-card {
      background-color: var(--card-bg);
      border: 1px solid var(--border);
      border-radius: 12px;
      padding: 10px 6px;
      text-align: center;
      cursor: pointer;
      box-shadow: var(--shadow);
      transition: border-color 0.2s, transform 0.2s;
      user-select: none;
    }

    .day-card:hover {
      transform: translateY(-2px);
      border-color: #d1d5db;
    }

    .day-card.active {
      border-color: var(--accent-blue);
      box-shadow: 0 0 0 2px rgba(59, 130, 246, 0.25), var(--shadow);
    }

    .day-name {
      font-size: 0.72rem;
      font-weight: 600;
      text-transform: uppercase;
      letter-spacing: 0.04em;
      color: var(--text-muted);
    }

    .day-glyph {
      font-size: 1.5rem;
      line-height: 1.4;
    }

    .day-temp {
      font-size: 0.92rem;
      font-weight: 700;
      font-variant-numeric: tabular-nums;
    }

    .day-temp .tmin {
      color: var(--accent-blue);
    }

    .day-temp .tmax {
      color: var(--accent-red);
    }

    .day-rain {
      font-size: 0.7rem;
      color: var(--accent-blue);
      font-variant-numeric: tabular-nums;
      min-height: 1.1em;
    }

    .day-sun {
      font-size: 0.62rem;
      color: var(--text-faint);
      font-variant-numeric: tabular-nums;
      margin-top: 2px;
    }

    .chart-container {
      position: relative;
      height: 46vh;
      min-height: 300px;
      background-color: var(--card-bg);
      border-radius: 12px;
      padding: 12px;
      border: 1px solid var(--border);
      box-shadow: var(--shadow);
    }

    .chart-container.cloud {
      height: 32vh;
      min-height: 240px;
      margin-top: 10px;
    }

    .day-cloud {
      font-size: 0.62rem;
      color: var(--text-muted);
      font-variant-numeric: tabular-nums;
    }

    .note {
      font-size: 0.7rem;
      color: var(--text-muted);
      margin-top: 10px;
      text-align: center;
    }

    .note a {
      color: var(--accent-blue);
      text-decoration: none;
    }

    #status {
      color: var(--text-muted);
      font-size: 0.85rem;
      padding: 20px;
      text-align: center;
    }
  </style>
</head>

<body>
  <a href="fulldata.php" class="home-btn"><i class="fa-solid fa-house"></i> Dashboard</a>

  <h1>Previsioni 7 giorni &mdash; Cesana</h1>
  <div class="subtitle" id="subtitle">Modello Open-Meteo &middot; risoluzione oraria</div>

  <div class="day-strip" id="day-strip"></div>

  <div class="chart-container">
    <canvas id="chart"></canvas>
    <div id="status">Caricamento previsioni&hellip;</div>
  </div>

  <div class="chart-container cloud">
    <canvas id="chart-cloud"></canvas>
  </div>

  <div class="note">
    Dati: <a href="https://open-meteo.com" target="_blank" rel="noopener">Open-Meteo</a> &middot;
    risoluzione oraria fino a 16 giorni (qui 7) &middot; il dettaglio a 15 minuti &egrave; sulla dashboard
  </div>

  <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
  <script>
    (function () {
      var LAT = 46.0186, LON = 11.9931;   // Cesana di Lentiai (BL), 264 m slm
      var REFRESH_MS = 15 * 60 * 1000;    // the model itself refreshes ~4x/hour

      var URL = 'https://api.open-meteo.com/v1/forecast'
        + '?latitude=' + LAT + '&longitude=' + LON
        + '&hourly=temperature_2m,precipitation,precipitation_probability,wind_speed_10m,weather_code,'
        + 'cloud_cover,cloud_cover_low,cloud_cover_mid,cloud_cover_high'
        + '&daily=weather_code,temperature_2m_max,temperature_2m_min,precipitation_sum,'
        + 'precipitation_probability_max,sunrise,sunset'
        + '&forecast_days=7&timezone=Europe%2FRome';

      /** WMO weather codes -> glyph + wording (the page is served as UTF-8). */
      var WMO = {
        0: ['☀️', 'Sereno'],
        1: ['🌤️', 'Poco nuvoloso'],
        2: ['⛅', 'Parz. nuvoloso'],
        3: ['☁️', 'Coperto'],
        45: ['🌫️', 'Nebbia'],
        48: ['🌫️', 'Nebbia gelata'],
        51: ['🌧️', 'Pioviggine'],
        53: ['🌧️', 'Pioviggine'],
        55: ['🌧️', 'Pioviggine forte'],
        56: ['🌨️', 'Pioviggine gelata'],
        57: ['🌨️', 'Pioviggine gelata'],
        61: ['🌧️', 'Pioggia debole'],
        63: ['🌧️', 'Pioggia'],
        65: ['🌧️', 'Pioggia forte'],
        66: ['🌨️', 'Pioggia gelata'],
        67: ['🌨️', 'Pioggia gelata'],
        71: ['❄️', 'Neve debole'],
        73: ['❄️', 'Neve'],
        75: ['❄️', 'Neve forte'],
        77: ['❄️', 'Granuli di neve'],
        80: ['🌦️', 'Rovesci'],
        81: ['🌦️', 'Rovesci'],
        82: ['⛈️', 'Rovesci forti'],
        85: ['🌨️', 'Rovesci di neve'],
        86: ['🌨️', 'Rovesci di neve'],
        95: ['⛈️', 'Temporale'],
        96: ['⛈️', 'Temporale e grandine'],
        99: ['⛈️', 'Temporale e grandine']
      };

      function wmo(code) { return WMO[code] || ['❓', '—']; }

      var chart = null;
      var cloudChart = null;
      // Fixed axis widths, shared by both charts, so their x axes line up.
      var AXIS_W_LEFT = 56, AXIS_W_RIGHT = 48;
      var data = null;
      var selectedDay = null;   // null = the whole week

      var statusEl = document.getElementById('status');
      var stripEl = document.getElementById('day-strip');

      /** "2026-08-29T14:00" -> Date. Already local: we asked for Europe/Rome. */
      function parse(s) { return new Date(s.replace(' ', 'T')); }

      function dayName(d, i) {
        if (i === 0) return 'Oggi';
        if (i === 1) return 'Domani';
        var n = d.toLocaleDateString('it-IT', { weekday: 'short' });
        return n.charAt(0).toUpperCase() + n.slice(1);
      }

      function hhmm(s) { return s.slice(11, 16); }

      /** "2026-08-29T14:00" (Europe/Rome wall time) -> epoch ms, using the
       *  offset the API reports, so it is right whatever the browser's zone. */
      function epoch(s) {
        var off = (data && data.utc_offset_seconds) || 0;
        return Date.UTC(+s.slice(0, 4), +s.slice(5, 7) - 1, +s.slice(8, 10),
          +s.slice(11, 13), +s.slice(14, 16)) - off * 1000;
      }

      /** Vertical dashed line at the current time, on both charts.
       *  The x axis is a category axis (one label per hour), so the position
       *  is interpolated between the two hours around now. The chart's hour
       *  strings are kept on chart.$times; nothing is drawn when now falls
       *  outside the plotted range (e.g. a future day is selected). */
      var nowLine = {
        id: 'nowLine',
        afterDatasetsDraw: function (c) {
          var t = c.$times;
          if (!t || t.length < 2) return;
          var now = Date.now(), i0 = epoch(t[0]), iN = epoch(t[t.length - 1]);
          if (now < i0 || now > iN) return;
          var i = 0;
          while (i < t.length - 2 && epoch(t[i + 1]) <= now) i++;
          var a = epoch(t[i]), b = epoch(t[i + 1]);
          var xs = c.scales.x;
          var x = xs.getPixelForValue(i) +
            (xs.getPixelForValue(i + 1) - xs.getPixelForValue(i)) * (now - a) / (b - a);
          var area = c.chartArea, ctx = c.ctx;
          ctx.save();
          ctx.strokeStyle = 'rgba(17, 24, 39, 0.75)';
          ctx.lineWidth = 1.5;
          ctx.setLineDash([5, 4]);
          ctx.beginPath();
          ctx.moveTo(x, area.top);
          ctx.lineTo(x, area.bottom);
          ctx.stroke();
          if (c.$nowLabel) {
            var txt = 'ora ' + new Date(now).toLocaleTimeString('it-IT',
              { hour: '2-digit', minute: '2-digit', timeZone: 'Europe/Rome' });
            ctx.setLineDash([]);
            ctx.font = '600 10px Inter, sans-serif';
            var w = ctx.measureText(txt).width + 8;
            var lx = Math.min(x + 4, area.right - w);
            ctx.fillStyle = 'rgba(17, 24, 39, 0.8)';
            ctx.fillRect(lx, area.top + 2, w, 15);
            ctx.fillStyle = '#fff';
            ctx.textBaseline = 'middle';
            ctx.fillText(txt, lx + 4, area.top + 9.5);
          }
          ctx.restore();
        }
      };

      /** Mean of the hourly total cloud cover over one calendar day, or null.
       *  Computed here rather than asking for a daily aggregate, so the request
       *  only uses variables the hourly grid is known to publish. */
      function dayCloud(day) {
        var h = data.hourly, sum = 0, n = 0;
        if (!h.cloud_cover) return null;
        for (var i = 0; i < h.time.length; i++) {
          if (h.time[i].slice(0, 10) === day && h.cloud_cover[i] !== null) {
            sum += h.cloud_cover[i]; n++;
          }
        }
        return n ? Math.round(sum / n) : null;
      }

      function buildStrip() {
        var d = data.daily;
        stripEl.innerHTML = '';
        d.time.forEach(function (day, i) {
          var w = wmo(d.weather_code[i]);
          var mm = d.precipitation_sum[i];
          var prob = d.precipitation_probability_max[i];
          var el = document.createElement('div');
          el.className = 'day-card' + (selectedDay === i ? ' active' : '');
          el.innerHTML =
            '<div class="day-name">' + dayName(parse(day + 'T00:00'), i) + '</div>' +
            '<div class="day-glyph" title="' + w[1] + '">' + w[0] + '</div>' +
            '<div class="day-temp"><span class="tmax">' + Math.round(d.temperature_2m_max[i]) + '°</span>' +
            ' / <span class="tmin">' + Math.round(d.temperature_2m_min[i]) + '°</span></div>' +
            '<div class="day-rain">' +
            ((mm && mm >= 0.05) ? mm.toFixed(1) + ' mm' : '') +
            ((prob === null || prob === undefined) ? '' : ' <span style="color:var(--text-faint)">' + prob + '%</span>') +
            '</div>' +
            (function () {
              var c = dayCloud(day);
              return c === null ? '' : '<div class="day-cloud" title="Copertura nuvolosa media">☁ ' + c + '%</div>';
            })() +
            '<div class="day-sun">↑' + hhmm(d.sunrise[i]) + ' ↓' + hhmm(d.sunset[i]) + '</div>';
          el.addEventListener('click', function () {
            // Clicking the selected day again goes back to the full week.
            selectedDay = (selectedDay === i) ? null : i;
            buildStrip();
            drawChart();
          });
          stripEl.appendChild(el);
        });
      }

      /** Slice of the hourly series to plot, given the day selection. */
      function range() {
        var t = data.hourly.time;
        if (selectedDay === null) return [0, t.length];
        var day = data.daily.time[selectedDay];
        var from = -1, to = t.length;
        for (var i = 0; i < t.length; i++) {
          if (t[i].slice(0, 10) === day) { if (from < 0) from = i; to = i + 1; }
        }
        return from < 0 ? [0, t.length] : [from, to];
      }

      function drawChart() {
        var h = data.hourly;
        var r = range();
        var times = h.time.slice(r[0], r[1]);
        var whole = selectedDay === null;

        var labels = times.map(function (s) {
          var d = parse(s);
          return whole
            ? d.toLocaleDateString('it-IT', { weekday: 'short' }) + ' ' + s.slice(11, 13) + 'h'
            : s.slice(11, 16);
        });

        var cfg = {
          data: {
            labels: labels,
            datasets: [
              {
                type: 'bar', label: 'Pioggia (mm)', yAxisID: 'mm',
                // Open-Meteo stamps rain with the END of its hour (12:00 =
                // 11-12); shifted by one so the bar at 11:00 is 11-12, as on
                // the Pioggia Prevista card. Temperature/wind are instants.
                data: h.precipitation.slice(r[0] + 1, r[1] + 1),
                backgroundColor: 'rgba(59, 130, 246, 0.45)',
                borderColor: 'rgba(59, 130, 246, 0.9)', borderWidth: 1, order: 3
              },
              {
                type: 'line', label: 'Probabilità (%)', yAxisID: 'pct',
                data: h.precipitation_probability.slice(r[0] + 1, r[1] + 1),
                borderColor: '#14b8a6', backgroundColor: 'rgba(20, 184, 166, 0.10)',
                borderWidth: 1.5, borderDash: [4, 3], pointRadius: 0, tension: 0.3,
                fill: true, order: 2
              },
              {
                type: 'line', label: 'Temperatura (°C)', yAxisID: 'temp',
                data: h.temperature_2m.slice(r[0], r[1]),
                borderColor: '#ef4444', borderWidth: 2, pointRadius: 0,
                tension: 0.35, fill: false, order: 1
              },
              {
                // Off by default: useful now and then, but it crowds the plot.
                type: 'line', label: 'Vento (km/h)', yAxisID: 'wind',
                data: h.wind_speed_10m.slice(r[0], r[1]),
                borderColor: '#f59e0b', borderWidth: 1.2, pointRadius: 0,
                tension: 0.3, fill: false, hidden: true, order: 4
              }
            ]
          },
          options: {
            responsive: true, maintainAspectRatio: false,
            interaction: { mode: 'index', intersect: false },
            plugins: {
              legend: { labels: { color: '#6b7280', boxWidth: 12, font: { size: 11 } } },
              tooltip: {
                callbacks: {
                  title: function (items) {
                    return parse(times[items[0].dataIndex]).toLocaleString('it-IT',
                      { weekday: 'long', day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' });
                  },
                  afterBody: function (items) {
                    return wmo(h.weather_code[r[0] + items[0].dataIndex])[1];
                  }
                }
              }
            },
            scales: {
              x: {
                ticks: {
                  color: '#6b7280', maxRotation: 0, autoSkip: true,
                  maxTicksLimit: whole ? 14 : 12, font: { size: 10 }
                },
                grid: { color: 'rgba(0,0,0,0.06)' }
              },
              temp: {
                position: 'left', afterFit: function (a) { a.width = AXIS_W_LEFT; }, title: { display: true, text: '°C', color: '#ef4444' },
                ticks: { color: '#ef4444', font: { size: 10 } },
                grid: { color: 'rgba(0,0,0,0.06)' }
              },
              mm: {
                position: 'right', beginAtZero: true,
                afterFit: function (a) { a.width = AXIS_W_RIGHT; },
                title: { display: true, text: 'mm', color: '#3b82f6' },
                ticks: { color: '#3b82f6', font: { size: 10 } },
                grid: { display: false }
              },
              // Hidden axes: the probability and the wind share the plot without
              // adding two more rulers to read.
              pct: { display: false, min: 0, max: 100 },
              wind: { display: false, beginAtZero: true }
            }
          }
        };

        if (chart) chart.destroy();
        cfg.plugins = [nowLine];
        chart = new Chart(document.getElementById('chart'), cfg);
        chart.$times = times;
        chart.$nowLabel = true;
        chart.draw();

        drawCloudChart(times, labels, whole, cfg.options.plugins.tooltip.callbacks.title);
      }

      /** Cloud cover on its own plot, same x range as the main chart.
       *  One horizontal band per layer, meteogram style, stacked the way the
       *  clouds are: Alte on top, then Medie, Basse, and the Totale at the
       *  bottom. Each band is its own 0-100 % scale, filled from its floor;
       *  a faint backdrop marks the 100 % ceiling. Instant values each hour,
       *  like temperature: no shift. */
      var LANE = 100, LANE_GAP = 20;
      var CLOUD_LANES = [   // bottom to top; distinct hues, none already used
        { label: 'Totale', key: 'cloud_cover',      color: '100, 116, 139' },  // on the main chart
        { label: 'Basse',  key: 'cloud_cover_low',  color: '124, 58, 237' },
        { label: 'Medie',  key: 'cloud_cover_mid',  color: '219, 39, 119' },
        { label: 'Alte',   key: 'cloud_cover_high', color: '8, 145, 178' }
      ];

      function drawCloudChart(times, labels, whole, titleCb) {
        var h = data.hourly;
        var r = range();
        if (cloudChart) cloudChart.destroy();
        if (!h.cloud_cover) return;

        var datasets = [];
        CLOUD_LANES.forEach(function (lane, i) {
          var base = i * (LANE + LANE_GAP);
          var raw = (h[lane.key] || []).slice(r[0], r[1]);
          datasets.push({
            type: 'line', label: lane.label, _raw: raw,
            data: raw.map(function (v) { return v === null ? null : base + v; }),
            borderColor: 'rgb(' + lane.color + ')',
            backgroundColor: 'rgba(' + lane.color + ', 0.45)',
            borderWidth: 1.4, pointRadius: 0, tension: 0.3,
            fill: { value: base }, order: 1
          });
          datasets.push({   // the empty band behind it, up to 100 %
            type: 'line', label: '', _backdrop: true,
            data: raw.map(function () { return base + LANE; }),
            borderWidth: 0, pointRadius: 0, pointHitRadius: 0,
            backgroundColor: 'rgba(' + lane.color + ', 0.07)',
            fill: { value: base }, order: 2
          });
        });

        cloudChart = new Chart(document.getElementById('chart-cloud'), {
          plugins: [nowLine],
          data: { labels: labels, datasets: datasets },
          options: {
            responsive: true, maintainAspectRatio: false,
            // Room where the main chart has its mm axis, so the hours line up.
            layout: { padding: { right: AXIS_W_RIGHT } },
            interaction: { mode: 'index', intersect: false },
            plugins: {
              // The y axis names the bands, so no legend.
              legend: { display: false },
              tooltip: {
                filter: function (item) { return !item.dataset._backdrop; },
                // Top band first, as on the plot.
                itemSort: function (a, b) { return b.datasetIndex - a.datasetIndex; },
                callbacks: {
                  title: titleCb,
                  label: function (item) {
                    var v = item.dataset._raw[item.dataIndex];
                    return ' Nubi ' + item.dataset.label.toLowerCase() + ': ' +
                      (v === null || v === undefined ? '—' : Math.round(v) + '%');
                  }
                }
              }
            },
            scales: {
              x: {
                // Same half-slot padding the bar dataset gives the main chart,
                // so hours (and the "now" line) line up between the two.
                offset: true,
                ticks: {
                  color: '#6b7280', maxRotation: 0, autoSkip: true,
                  maxTicksLimit: whole ? 14 : 12, font: { size: 10 }
                },
                grid: { color: 'rgba(0,0,0,0.06)' }
              },
              y: {
                afterFit: function (a) { a.width = AXIS_W_LEFT; },
                min: 0, max: CLOUD_LANES.length * (LANE + LANE_GAP) - LANE_GAP,
                // One tick per band, at its middle, carrying the band's name.
                afterBuildTicks: function (axis) {
                  axis.ticks = CLOUD_LANES.map(function (l, i) {
                    return { value: i * (LANE + LANE_GAP) + LANE / 2 };
                  });
                },
                ticks: {
                  font: { size: 10, weight: '600' },
                  color: function (ctx) {
                    var l = CLOUD_LANES[ctx.index];
                    return l ? 'rgb(' + l.color + ')' : '#64748b';
                  },
                  callback: function (v, i) { return CLOUD_LANES[i] ? CLOUD_LANES[i].label : ''; }
                },
                grid: { display: false }
              }
            }
          }
        });
        cloudChart.$times = times;
        cloudChart.draw();
      }

      function load() {
        fetch(URL, { cache: 'no-store' })
          .then(function (r) {
            if (!r.ok) throw new Error('HTTP ' + r.status);
            return r.json();
          })
          .then(function (j) {
            if (!j || !j.hourly || !j.daily) throw new Error('payload');
            data = j;
            statusEl.style.display = 'none';
            document.getElementById('subtitle').textContent =
              'Modello Open-Meteo · risoluzione oraria · aggiornato ' +
              new Date().toLocaleTimeString('it-IT', { hour12: false });
            buildStrip();
            drawChart();
          })
          .catch(function () {
            statusEl.style.display = '';
            statusEl.textContent = 'Previsione non disponibile';
          });
      }

      load();
      setInterval(function () { if (!document.hidden) load(); }, REFRESH_MS);
      // Move the "now" line along between forecast refreshes.
      setInterval(function () {
        if (document.hidden) return;
        if (chart) chart.draw();
        if (cloudChart) cloudChart.draw();
      }, 60 * 1000);
    })();
  </script>
<script src="visite.js?v=2" defer></script>
</body>

</html>
