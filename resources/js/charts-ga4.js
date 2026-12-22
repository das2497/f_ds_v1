/* Analytics dashboard — Chart.js charts, sparklines, channel drill-down and
   the date-range form. Reads window.ga4ChartData (server-rendered). */
import { Chart, LineController, LineElement, PointElement, BarController, BarElement, LinearScale, CategoryScale, Tooltip, Legend, Filler } from 'chart.js';
import ChartDataLabels from 'chartjs-plugin-datalabels';

Chart.register(LineController, LineElement, PointElement, BarController, BarElement, LinearScale, CategoryScale, Tooltip, Legend, Filler, ChartDataLabels);

function cssVar(name, fallback) {
  var v = getComputedStyle(document.documentElement).getPropertyValue(name).trim();
  return v || fallback;
}

function escapeHtml(text) {
  var div = document.createElement("div");
  div.textContent = text;
  return div.innerHTML;
}

document.addEventListener("DOMContentLoaded", function () {
  // One palette for every chart: blue = main series, orange = second,
  // then green / amber / violet / pink. Matches the brand CTA blue.
  var BRAND_BLUE = cssVar("--color-accent", "#2563EB");
  var ORANGE = "#eb6834";
  var palette = [BRAND_BLUE, ORANGE, "#1baf7a", "#eda100", "#8b5cf6", "#ec4899"];
  var data = window.ga4ChartData || {};
  var isDark = document.documentElement.getAttribute("data-theme") === "dark";
  var headingColor = cssVar("--color-heading", "#111827");
  var mutedColor = cssVar("--color-text-muted", "#64748B");
  var gridColor = isDark ? "rgba(255,255,255,0.08)" : "rgba(0,0,0,0.05)";
  var tooltipBg = isDark ? "#334155" : "#111827";

  // ---------- Date range form: show the date inputs for "Custom range" ----------
  var rangeSelect = document.querySelector("[data-range-select]");
  var customRange = document.querySelector("[data-custom-range]");
  if (rangeSelect && customRange) {
    rangeSelect.addEventListener("change", function () {
      var isCustom = rangeSelect.value === "custom";
      customRange.hidden = !isCustom;
      if (isCustom) {
        customRange.querySelector("input").focus();
      } else {
        rangeSelect.form.submit();
      }
    });
  }

  // ---------- KPI sparklines ----------
  var sparks = data.sparks || {};
  document.querySelectorAll("canvas[data-spark]").forEach(function (canvas) {
    var series = sparks[canvas.getAttribute("data-spark")];
    if (!series || !series.length) {
      canvas.parentElement.hidden = true;
      return;
    }
    new Chart(canvas, {
      type: "line",
      data: {
        labels: series.map(function (_, i) { return i; }),
        datasets: [{
          data: series,
          borderColor: BRAND_BLUE,
          backgroundColor: "rgba(37, 99, 235, 0.10)",
          fill: true,
          borderWidth: 1.5,
          pointRadius: 0,
          cubicInterpolationMode: "monotone"
        }]
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        animation: false,
        events: [],
        plugins: { legend: { display: false }, tooltip: { enabled: false }, datalabels: { display: false } },
        scales: { x: { display: false }, y: { display: false, beginAtZero: true } }
      }
    });
  });

  // ---------- Users & Sessions Over Time, with the comparison period ----------
  var trendEl = document.getElementById("chartTrend");
  var trend = data.dailyTrend || [];
  var prior = data.priorDailyTrend || [];
  if (trendEl && trend.length) {
    new Chart(trendEl, {
      type: "line",
      data: {
        labels: trend.map(function (d) { return d.date; }),
        datasets: [
          {
            label: "Users",
            data: trend.map(function (d) { return d.totalUsers; }),
            borderColor: BRAND_BLUE,
            backgroundColor: BRAND_BLUE,
            // monotone: smooth, but never dips below a real value
            cubicInterpolationMode: "monotone",
            pointRadius: 2,
            borderWidth: 2
          },
          {
            label: "Sessions",
            data: trend.map(function (d) { return d.sessions; }),
            borderColor: ORANGE,
            backgroundColor: ORANGE,
            cubicInterpolationMode: "monotone",
            pointRadius: 2,
            borderWidth: 2
          },
          {
            // Day 1 of the comparison period lines up with day 1 here.
            label: "Sessions (comparison)",
            data: trend.map(function (_, i) { return prior[i] ? prior[i].sessions : null; }),
            priorDates: trend.map(function (_, i) { return prior[i] ? prior[i].date : ""; }),
            borderColor: mutedColor,
            backgroundColor: mutedColor,
            borderDash: [5, 4],
            cubicInterpolationMode: "monotone",
            pointRadius: 0,
            borderWidth: 1.5
          }
        ]
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        interaction: { mode: "index", intersect: false },
        plugins: {
          legend: { position: "top", labels: { color: headingColor, boxWidth: 10 } },
          tooltip: {
            backgroundColor: tooltipBg,
            callbacks: {
              label: function (ctx) {
                var extra = ctx.dataset.priorDates ? " (" + ctx.dataset.priorDates[ctx.dataIndex] + ")" : "";
                return ctx.dataset.label + extra + ": " + ctx.formattedValue;
              }
            }
          },
          datalabels: { display: false }
        },
        scales: {
          x: { grid: { display: false }, ticks: { color: mutedColor, font: { size: 10 }, maxRotation: 0, autoSkip: true, maxTicksLimit: 10 } },
          y: { beginAtZero: true, grid: { color: gridColor }, ticks: { color: mutedColor, precision: 0 } }
        }
      }
    });
  }

  // ---------- Traffic by Channel (horizontal bar, sessions + share) ----------
  var channelEl = document.getElementById("chartChannel");
  var channels = data.trafficByChannel || [];
  var channelSelect = document.querySelector("[data-channel-select]");
  if (channelEl && channels.length) {
    var totalSessions = channels.reduce(function (sum, c) { return sum + c.sessions; }, 0) || 1;
    new Chart(channelEl, {
      type: "bar",
      data: {
        labels: channels.map(function (c) { return c.channel; }),
        datasets: [{
          data: channels.map(function (c) { return c.sessions; }),
          backgroundColor: channels.map(function (_, i) { return palette[i % palette.length]; }),
          borderRadius: 4,
          barThickness: 22
        }]
      },
      options: {
        indexAxis: "y",
        responsive: true,
        maintainAspectRatio: false,
        onClick: function (_, elements) {
          if (!elements.length || !channelSelect) return;
          channelSelect.value = channels[elements[0].index].channel;
          channelSelect.dispatchEvent(new Event("change"));
        },
        onHover: function (event, elements) {
          event.native.target.style.cursor = elements.length ? "pointer" : "default";
        },
        plugins: {
          legend: { display: false },
          tooltip: { backgroundColor: tooltipBg },
          datalabels: {
            anchor: "end",
            align: "right",
            color: headingColor,
            font: { weight: "700", size: 11 },
            formatter: function (value) {
              return value.toLocaleString() + " · " + Math.round((value / totalSessions) * 100) + "%";
            }
          }
        },
        scales: {
          x: { display: false, grace: "35%" },
          y: { grid: { display: false }, ticks: { color: headingColor, font: { size: 11 } } }
        }
      }
    });
  }

  // ---------- Channel drill-down: landing pages ----------
  var drill = document.querySelector("[data-channel-drill]");
  if (drill && channelSelect) {
    var results = drill.querySelector("[data-channel-results]");
    channelSelect.addEventListener("change", function () {
      var channel = channelSelect.value;
      if (!channel) {
        results.innerHTML = "";
        return;
      }
      results.innerHTML = '<div class="text-muted-slate"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>Loading landing pages…</div>';
      var url = drill.getAttribute("data-url");
      url += (url.indexOf("?") === -1 ? "?" : "&") + "channel=" + encodeURIComponent(channel);

      fetch(url, { headers: { "Accept": "application/json" } })
        .then(function (res) { return res.json().then(function (body) { return { ok: res.ok, body: body }; }); })
        .then(function (response) {
          if (!response.ok) {
            results.innerHTML = '<div class="text-danger">' + escapeHtml(response.body.error || "Couldn't load landing pages.") + "</div>";
            return;
          }
          var pages = response.body.pages || [];
          if (!pages.length) {
            results.innerHTML = '<div class="text-muted-slate">No landing pages for this channel in this period.</div>';
            return;
          }
          results.innerHTML = '<table class="table table-sm ga4-drill-table mb-0"><thead><tr><th>Landing page</th><th class="text-end">Sessions</th><th class="text-end">Key events</th></tr></thead><tbody>' +
            pages.map(function (p) {
              return '<tr><td class="text-break">' + escapeHtml(p.page) + '</td><td class="text-end">' + p.sessions.toLocaleString() + '</td><td class="text-end">' + p.keyEvents.toLocaleString() + "</td></tr>";
            }).join("") + "</tbody></table>";
        })
        .catch(function () {
          results.innerHTML = '<div class="text-danger">Couldn\'t load landing pages. Try again.</div>';
        });
    });
  }

  // ---------- Live Now (polls the realtime endpoint, no processing lag) ----------
  var liveCountEl = document.getElementById("ga4-live-count");
  var liveWrapEl = document.getElementById("ga4-live-now");
  if (liveCountEl && window.ga4RealtimeUrl) {
    var pollLiveNow = function () {
      fetch(window.ga4RealtimeUrl, { headers: { "Accept": "application/json" } })
        .then(function (res) { return res.json(); })
        .then(function (payload) {
          if (!payload.configured || payload.error) {
            return;
          }
          liveCountEl.textContent = payload.activeUsers;
          if (liveWrapEl && payload.topPages && payload.topPages.length) {
            liveWrapEl.title = "Active on: " + payload.topPages.map(function (p) { return p.page + " (" + p.activeUsers + ")"; }).join(", ");
          }
        })
        .catch(function () { /* transient network/API hiccup — keep the last known count */ });
    };

    pollLiveNow();
    setInterval(pollLiveNow, 20000);
  }
});
