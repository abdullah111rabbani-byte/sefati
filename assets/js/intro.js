(function () {
  "use strict";

  var intro = document.getElementById("futureIntro");
  if (!intro) return;

  var storageKey = "apexscaleFutureIntroSeen";
  var reduceMotion = window.matchMedia("(prefers-reduced-motion: reduce)").matches;
  var duration = reduceMotion ? 800 : 4600;
  var fallbackTimer;

  function wasSeen() {
    try {
      return window.localStorage.getItem(storageKey) === "true";
    } catch (error) {
      return false;
    }
  }

  function markSeen() {
    try {
      window.localStorage.setItem(storageKey, "true");
    } catch (error) {
      // Storage can be unavailable in private/file contexts; the fallback still works.
    }
  }

  function finish() {
    window.clearTimeout(fallbackTimer);
    markSeen();
    intro.classList.add("is-hidden");
    document.body.classList.remove("future-intro-active");
    window.setTimeout(function () {
      intro.remove();
    }, reduceMotion ? 10 : 750);
  }

  if (wasSeen()) {
    intro.remove();
    return;
  }

  document.body.classList.add("future-intro-active");

  var profile = intro.querySelector(".future-intro__profile img");
  if (profile) {
    profile.addEventListener("error", function () {
      if (profile.dataset.fallback && !profile.dataset.fallbackApplied) {
        profile.dataset.fallbackApplied = "true";
        profile.src = profile.dataset.fallback;
      }
    }, { once: false });
  }

  var bar = document.getElementById("introProgressBar");
  var text = document.getElementById("introProgress");
  var started = performance.now();

  function tick(now) {
    var elapsed = now - started;
    var progress = Math.min(100, Math.max(0, (elapsed / duration) * 100));
    var eased = progress < 80 ? progress : 80 + (progress - 80) * 1.18;
    eased = Math.min(100, eased);
    if (bar) bar.style.width = eased + "%";
    if (text) text.textContent = String(Math.floor(eased));
    if (elapsed < duration) {
      window.requestAnimationFrame(tick);
    } else {
      finish();
    }
  }

  window.requestAnimationFrame(tick);
  fallbackTimer = window.setTimeout(finish, duration + 3000);

  var canvas = document.getElementById("introParticles");
  if (!canvas || reduceMotion) return;

  var context = canvas.getContext("2d");
  var particles = [];
  var width = 0;
  var height = 0;

  function resize() {
    var ratio = Math.min(window.devicePixelRatio || 1, 2);
    width = window.innerWidth;
    height = window.innerHeight;
    canvas.width = width * ratio;
    canvas.height = height * ratio;
    canvas.style.width = width + "px";
    canvas.style.height = height + "px";
    context.setTransform(ratio, 0, 0, ratio, 0, 0);
  }

  function createParticles() {
    var count = width < 600 ? 30 : 58;
    particles = Array.from({ length: count }, function () {
      return {
        x: Math.random() * width,
        y: Math.random() * height,
        r: .35 + Math.random() * 1.35,
        vx: (Math.random() - .5) * .16,
        vy: -.06 - Math.random() * .2,
        alpha: .18 + Math.random() * .55
      };
    });
  }

  function draw() {
    context.clearRect(0, 0, width, height);
    particles.forEach(function (particle) {
      particle.x += particle.vx;
      particle.y += particle.vy;
      if (particle.y < -5) particle.y = height + 5;
      if (particle.x < -5) particle.x = width + 5;
      if (particle.x > width + 5) particle.x = -5;
      context.beginPath();
      context.arc(particle.x, particle.y, particle.r, 0, Math.PI * 2);
      context.fillStyle = "rgba(133, 220, 255," + particle.alpha + ")";
      context.shadowBlur = 8;
      context.shadowColor = "#58dfff";
      context.fill();
    });
    context.shadowBlur = 0;
    if (intro.isConnected) window.requestAnimationFrame(draw);
  }

  resize();
  createParticles();
  window.addEventListener("resize", function () {
    resize();
    createParticles();
  });
  window.requestAnimationFrame(draw);
})();
