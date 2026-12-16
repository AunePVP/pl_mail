(function () {
    "use strict";
    // This script is the ONLY script that can run in here. `script-src
    // 'nonce-…'` in the CSP above means markup arriving in an email cannot
    // execute even if it somehow survived the sanitizer — it has no nonce, and
    // it cannot read this one, because reading it would require running.
    var send = function (message) { parent.postMessage(message, "*"); };

    // A sender's viewport units, taken back out. The inline styles are the
    // mail's design and survive the sanitizer, so `min-height: 100vh` arrives
    // intact — and in here "the viewport" is this frame, whose height is
    // whatever was last reported from in here. A wrapper that is one viewport
    // tall with a footer under it measures viewport + footer, the frame grows
    // to fit, the wrapper is a viewport tall again, and the message runs away
    // down the page a footer at a time, taking everything below it along.
    // Nothing sized by the viewport can mean anything in a frame sized by its
    // content, so those declarations go and the element takes its own height.
    var VIEWPORT_UNIT = /[\d.](?:[sld]?v(?:h|b|min|max))\b/i;
    var dropViewportUnits = function () {
        document.querySelectorAll("[style]").forEach(function (element) {
            var style = element.style;
            for (var i = style.length - 1; i >= 0; i--) {
                var property = style[i];
                if (VIEWPORT_UNIT.test(style.getPropertyValue(property))) { style.removeProperty(property); }
            }
        });
    };
    dropViewportUnits();

    // FORK (FORK.md 32): this frame never scrolls as a whole.
    //
    // It is as tall as its content, so its own scrollbars have nothing to do
    // — and when one appeared anyway it changed the very thing being measured.
    // A mail with one part a few pixels wider than the frame (a table at
    // `width: 100%` with a left margin is enough) got a horizontal scrollbar.
    // That bar takes its thickness off the frame's height, so the content no
    // longer fitted and a vertical bar came too, which made the text narrower,
    // which made it wrap onto one more line. That taller height was reported,
    // the frame grew, both bars went, the text was a line shorter again, a
    // height one bar lower was reported, the frame shrank, the bars came
    // back: two layouts taking turns sixty times a second, and a message
    // nobody could read. With different numbers the same thing came to rest
    // with both bars showing and the message a bar too short.
    //
    // With the root clipped, the viewport has no scrollbars in any state, so
    // the width the content is laid out in no longer depends on the height
    // the parent gave the frame. `overflow-x: auto` on <body> (see the frame
    // document) stops being handed up to the viewport and applies to the body
    // itself: a wide table still scrolls sideways, and the bar it scrolls with
    // sits in the flow under the content, inside what measure() reads.
    //
    // Set here and not in the stylesheet on purpose: if this script ever does
    // not run, nothing reports a height, the frame stays at its floor, and the
    // message must still scroll inside it.
    document.documentElement.style.overflow = "hidden";

    // FORK (FORK.md 38): and <body> never scrolls down. Being the box that
    // scrolls sideways makes it one that can scroll down too (overflow-x:
    // auto turns a visible overflow-y into auto), and a mail can stand out
    // below a body of auto height without being taller: Gmail's no-wrap
    // trick, non-breaking spaces at `line-height: 0`, is a line of no height
    // whose letters hang 8px under it. A Netflix mail scrolled those 8px with
    // a scrollbar of its own. Clipped, and measured by the body's own height
    // below, rather than the height of what it holds.
    document.body.style.overflowY = "hidden";

    // FORK (FORK.md 33): a mail wider than the frame is shrunk to fit it, the
    // way Apple Mail shows it, instead of scrolling sideways.
    //
    // Newsletters are built 600 to 700 pixels wide, and the rules that would
    // make them narrower on a small screen do not survive the sanitizer (a
    // media query cannot be written onto an element). In a reading pane of
    // 640 pixels eight mails in ten stood a few pixels proud of it.
    //
    // Everything is measured before anything is zoomed, and what is zoomed is
    // a wrapper made here rather than <body>: the heights reported below are
    // read off the root and the body, and a zoom on either would have each
    // browser answer in its own units. The wrapper takes the width the mail
    // asked for, so a design's own background still reaches its own edge, and
    // is then scaled by frame over content. A part at `width: 100%` with a
    // margin is wider than any box it is given, which is why the content is
    // measured a second time once the wrapper has its width.
    //
    // Not below half size: text that small is not read, it is scrolled to, so
    // from there on the sheet scrolls sideways as it did before.
    //
    // Fitted again whenever the width to fit into or the content can have
    // changed (the frame's width, an image arriving, a quote unfolded), and
    // never because the frame's HEIGHT did: nothing in here reads it.
    var FIT_FLOOR = 0.5;
    var script = document.currentScript;
    var sheet = null;
    var fittedFor = -1;
    var fit = function () {
        var body = document.body;
        var room = document.documentElement.clientWidth;
        fittedFor = room;
        if (room <= 0) { return; }

        // No scrollbar while this measures. Left at `auto`, the body grew one
        // for the moment between the old zoom going and the new one arriving,
        // Chromium still counted it in the height read straight afterwards,
        // and the frame kept a bar's worth of empty sheet at every change of
        // width.
        body.style.overflowX = "hidden";
        if (sheet) { sheet.style.zoom = ""; sheet.style.width = ""; }

        var natural = body.scrollWidth;
        if (natural > room + 1) {
            if (!sheet) {
                sheet = document.createElement("div");
                sheet.setAttribute("data-plmail-fit", "");
                while (body.firstChild && body.firstChild !== script) { sheet.appendChild(body.firstChild); }
                body.insertBefore(sheet, body.firstChild);
            }

            sheet.style.width = natural + "px";
            var scale = room / body.scrollWidth;
            if (scale < FIT_FLOOR) {
                scale = FIT_FLOOR;
                sheet.style.width = Math.floor(room / scale) + "px";
            }
            // Rounded down, so that what is left of a pixel is never one too many.
            sheet.style.zoom = String(Math.floor(scale * 10000) / 10000);
        }

        body.style.overflowX = "";
    };
    fit();
    window.addEventListener("load", fit);
    // The width to fit into. A ResizeObserver as well as `resize`, and made
    // before the one further down that reports heights: when the page around
    // the frame changes its width, the observers run a frame BEFORE the resize
    // event, and the height would be read off the old fit.
    var refit = function () { if (document.documentElement.clientWidth !== fittedFor) { fit(); } };
    window.addEventListener("resize", refit);
    if (window.ResizeObserver) { new ResizeObserver(refit).observe(document.documentElement); }
    // FORK (FORK.md 37): once a frame for every picture that arrived in it.
    // Each fit() lays the page out three times; a newsletter's eighty
    // pictures arriving one by one were two hundred and forty layouts. A
    // requestAnimationFrame runs before the observer below reads the height,
    // so that still reads the fitted page.
    var fitQueued = false;
    var fitSoon = function () {
        if (fitQueued) { return; }
        fitQueued = true;
        window.requestAnimationFrame(function () { fitQueued = false; fit(); });
    };
    document.addEventListener("load", function (event) { if (event.target && event.target.nodeName === "IMG") { fitSoon(); } }, true);
    document.addEventListener("click", function (event) {
        if (event.target && event.target.closest && event.target.closest("[data-plmail-quote-toggle]")) { setTimeout(fit, 0); }
    });

    var lastHeight = -1;
    var lastWidth = window.innerWidth;
    var measure = function () {
        return Math.max(
            // FORK (FORK.md 38): offsetHeight, not scrollHeight: what stands
            // out below the body is clipped (above), and counting it left a
            // strip of the sheet's white under the mail's own colour.
            document.body.offsetHeight,
            document.documentElement.scrollHeight
        );
    };
    var reportHeight = function (force) {
        var height = measure();
        if (force === true || height !== lastHeight) { lastHeight = height; send({ plmail: "height", height: height }); }
    };
    // Set while a collapse is waiting for the parent to shrink the frame — see
    // the quote toggle below, which is the only thing that sets it.
    var shrinking = false;
    var changed = function () { if (shrinking) { return; } reportHeight(false); };

    // The backstop for the same loop by any other route — a stylesheet rule
    // rather than an inline style, which dropViewportUnits() does not reach.
    // What a loop looks like from in here: the parent made the frame taller,
    // the width did not change, and the content grew by exactly as much as the
    // frame did. That is the content following the frame, not the content
    // changing, so it is taken as read and not reported: reporting it is what
    // closes the loop. Resize steps run before ResizeObserver callbacks, so
    // the observer below then finds nothing new either.
    //
    // "By exactly as much" is the whole test, and it has to be. A first version
    // swallowed ANY height it found after a resize, and an image that happened
    // to arrive between the parent's resize and this handler was swallowed
    // with it — the message was cut off at the height it had before the image.
    // An image adds its own height; only a viewport-sized element adds the
    // frame's.
    var lastFrameHeight = window.innerHeight;
    var resized = function () {
        shrinking = false;
        var grewBy = window.innerHeight - lastFrameHeight;
        lastFrameHeight = window.innerHeight;

        if (window.innerWidth !== lastWidth) { lastWidth = window.innerWidth; changed(); return; }

        var height = measure();
        if (grewBy !== 0 && Math.abs((height - lastHeight) - grewBy) <= 1) { lastHeight = height; return; }

        changed();
    };

    window.addEventListener("load", changed);
    document.addEventListener("DOMContentLoaded", changed);
    // Images settle after layout, and a mail is mostly images.
    window.addEventListener("resize", resized);
    if (window.ResizeObserver) { new ResizeObserver(changed).observe(document.documentElement); }

    // Link preview. Detected in here because this is where the links are;
    // DRAWN by the parent, because a status bar the message could paint over
    // is a status bar that can lie about where a link goes.
    document.addEventListener("mouseover", function (event) {
        var anchor = event.target && event.target.closest ? event.target.closest("a[href]") : null;
        if (anchor) { send({ plmail: "link", href: anchor.href }); }
    });
    document.addEventListener("mouseout", function (event) {
        var anchor = event.target && event.target.closest ? event.target.closest("a[href]") : null;
        if (anchor) { send({ plmail: "link", href: null }); }
    });

    // A mailto: link, handed to the parent to open in plMail's own composer.
    // Left alone, the sanitizer's target=_blank and this frame's
    // allow-popups sent it to whatever mail program the system has — away
    // from the app the reader is writing mail in. Only a plain click: a
    // modified one (new tab, new window, the context menu's choices) keeps
    // meaning what the browser says it means. Only the href crosses, and the
    // parent checks it is a mailto: before acting on it.
    document.addEventListener("click", function (event) {
        if (event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) { return; }

        var anchor = event.target && event.target.closest ? event.target.closest("a[href]") : null;
        if (!anchor || !/^mailto:/i.test(anchor.href)) { return; }

        event.preventDefault();
        send({ plmail: "mailto", href: String(anchor.href).slice(0, 8192) });
    });

    // A press anywhere in the message, so that a menu open in the page around
    // it can close (#807). Nothing about the press crosses but the fact of it.
    // Capture phase: a mail's own markup cannot stop it on the way down,
    // because no script of the mail's can run.
    document.addEventListener("pointerdown", function () { send({ plmail: "pointerdown" }); }, true);

    // Keys, handed to the parent. This document is a frame of its own, so a
    // key pressed after clicking into a message goes nowhere near the page
    // around it — and the keyboard shortcuts stopped working the moment a mail
    // was clicked on. Only the facts of the key cross, never the event, and
    // never one typed into a field a mail brought with it. Whether it means
    // anything is the parent's to decide.
    document.addEventListener("keydown", function (event) {
        var target = event.target;
        if (target && target.closest && target.closest("input, textarea, select, [contenteditable]")) { return; }
        send({
            plmail: "key",
            key: String(event.key).slice(0, 16),
            shiftKey: event.shiftKey === true,
            ctrlKey: event.ctrlKey === true,
            metaKey: event.metaKey === true,
            altKey: event.altKey === true
        });
    });

    // "Show quoted text". The wrapper and its toggle are server-rendered by
    // QuoteCollapser (a [data-plmail-quote] hidden by default, its button the
    // immediately-preceding sibling). Flipping [hidden] here — inside the frame,
    // under this nonce — keeps the toggle within the one script that may run:
    // the button is inert markup an email could forge, but forging it only
    // reveals a quote, and the height is re-reported forcibly so the frame grows
    // to fit what was just shown.
    document.addEventListener("click", function (event) {
        var toggle = event.target && event.target.closest
            ? event.target.closest("[data-plmail-quote-toggle]") : null;
        if (!toggle) { return; }

        var quote = toggle.nextElementSibling;
        if (!quote || !quote.hasAttribute("data-plmail-quote")) {
            quote = document.querySelector("[data-plmail-quote]");
        }
        if (!quote) { return; }

        var nowHidden = !quote.hasAttribute("hidden");
        if (nowHidden) { quote.setAttribute("hidden", ""); } else { quote.removeAttribute("hidden"); }

        toggle.setAttribute("aria-expanded", nowHidden ? "false" : "true");
        var label = nowHidden
            ? toggle.getAttribute("data-label-show")
            : toggle.getAttribute("data-label-hide");
        if (label) { toggle.setAttribute("aria-label", label); toggle.setAttribute("title", label); }

        // Hiding is the one change measure() cannot see. scrollHeight is never
        // less than the viewport, and in here the viewport is the frame — which
        // is as tall as the quote it was just grown for. So the measurement
        // after a collapse was the height before it, and the message kept a
        // quote's worth of blank sheet under it (#37).
        //
        // The root element's own box is not held up by the viewport, so that is
        // what is reported instead. It can come out too small — content that
        // overflows its box is not in it — and that corrects itself: the parent
        // shrinks the frame, the resize handler measures again, and scrollHeight
        // now has a viewport small enough to say so.
        //
        // `shrinking` holds every other report until the parent has answered.
        // Without it the ResizeObserver, which fires for the very box that just
        // got smaller, measured the old way while the frame was still tall and
        // sent the old height straight after this one. The timer is for a frame
        // already at its floor, which the parent does not resize at all.
        if (nowHidden) {
            var collapsed = document.documentElement.offsetHeight;
            if (collapsed > 0 && collapsed < lastHeight) {
                lastHeight = collapsed;
                shrinking = true;
                send({ plmail: "height", height: collapsed });
                setTimeout(function () { if (shrinking) { shrinking = false; changed(); } }, 500);
                return;
            }
        }

        reportHeight(true);
    });

    window.addEventListener("message", function (event) {
        // The parent is the only window that can reach us.
        if (event.source !== parent || !event.data || typeof event.data !== "object") { return; }

        // A message from the parent is proof its listener is live NOW. This
        // frame's first height report is parsed and sent synchronously, before
        // the parent's Stimulus controller connects — on a full page load the
        // app's module script is deferred — so that first report lands with no
        // listener and is dropped, and the dedupe above then never re-sends the
        // unchanged height. The frame stays at its 80px minimum with the whole
        // message scrolling inside it. The parent asks for a measurement once
        // it is listening; answer it unconditionally.
        if (event.data.plmail === "measure") { reportHeight(true); }

        if (event.data.plmail === "show-images") {
            document.querySelectorAll("img[data-plmail-src]").forEach(function (img) {
                // The stored value is already a proxy URL on our own origin —
                // built server-side. There is no path from here back to the
                // sender's host, whatever this code does.
                img.src = img.getAttribute("data-plmail-src");
                img.removeAttribute("data-plmail-src");
                img.removeAttribute("data-plmail-blocked");
                // The shaped placeholder has done its job; the real image
                // brings its own ratio. Left behind, this attribute is inert —
                // every rule that reads it is scoped to data-plmail-blocked,
                // which has just gone — but a stale claim about a box is the
                // kind of thing that is true until somebody writes one rule.
                img.removeAttribute("data-plmail-box");
            });
            // A picture's sources, proxied server-side like the src above. Put
            // back as well, or the browser goes on drawing the <img> fallback
            // where the sender asked for a different picture at this width.
            document.querySelectorAll("[data-plmail-srcset]").forEach(function (element) {
                element.setAttribute("srcset", element.getAttribute("data-plmail-srcset"));
                element.removeAttribute("data-plmail-srcset");
                element.removeAttribute("data-plmail-blocked");
            });
            document.querySelectorAll("[data-plmail-style]").forEach(function (element) {
                element.setAttribute("style", element.getAttribute("data-plmail-style"));
                element.removeAttribute("data-plmail-style");
                element.removeAttribute("data-plmail-blocked");
            });
            // The restored styles are the sender's originals, units and all.
            dropViewportUnits();
            reportHeight();
        }

        if (event.data.plmail === "theme" && event.data.vars) {
            var vars = event.data.vars;
            document.body.style.background = vars.sheet || "";
            document.body.style.color = vars.ink || "";
            var rule = document.createElement("style");
            rule.textContent = "a{color:" + (vars.link || "#1d4ed8").replace(/[^a-zA-Z0-9(),.%# ]/g, "") + "}";
            document.head.appendChild(rule);
        }
    });

    reportHeight();
})();
