import { test, expect } from "./support/test";
import type { Locator, Page } from "@playwright/test";
import { mailRow, seed } from "./support/config";

/**
 * FORK (FORK.md 32, 33): the reading frame has no scrollbars of its own, and a
 * mail wider than the frame is shrunk to fit it.
 *
 * The frame is sized to its content, so the only scrollbar a reader should
 * meet is the pane's. A mail with one part a little wider than the frame got a
 * horizontal scrollbar inside the frame all the same; that bar took its
 * thickness off the frame's height, a vertical bar followed, the text wrapped
 * onto one more line, the taller height was reported, the frame grew, both
 * bars went and the whole thing started again. A customer-service mail from a
 * drugstore chain did exactly that: two layouts taking turns sixty times a
 * second, unreadable.
 *
 * Playwright starts headless Chromium with `--hide-scrollbars`, and without
 * scrollbars none of this can happen — which is how the rest of the suite
 * never saw it. This file takes the flag off.
 *
 * The body is put straight into the open message's frame document, in place of
 * the seeded one: the same styles, the same frame script, the same parent
 * controller, and a body whose measurements the test can choose.
 *
 * ⚠ Run `php bin/console asset-map:compile` after changing assets/.
 */
test.use({ launchOptions: { ignoreDefaultArgs: ["--hide-scrollbars"] } });

/** Kept in sync with App\Command\Test\SeedRenderingCommand::SUBJECT_LONG. */
const SUBJECT = "E2E Long Body";

/** What the body below is tall when nothing in it wraps. */
const CONTENT_HEIGHT = 20 + 700 + 40;

test.beforeEach(() => {
    seed("seed-mail", "seed-rendering");
});

const frame = (page: Page): Locator => page.locator("[data-mail--message-frame-target='frame']").first();

async function openMessage(page: Page): Promise<void> {
    await page.goto("/mail/inbox");
    await mailRow(page, SUBJECT).click();
    await expect(frame(page)).toBeVisible();
    await expect.poll(async () => (await frame(page).boundingBox())?.height ?? 0).toBeGreaterThan(400);
}

/** Replaces the message in the frame, keeping its document and its script. */
async function showBody(page: Page, body: string): Promise<void> {
    await frame(page).evaluate((element, html) => {
        const iframe = element as HTMLIFrameElement;
        const document = iframe.srcdoc;
        const from = document.indexOf("<body>") + "<body>".length;
        const to = document.lastIndexOf("<script>");

        iframe.style.height = "80px";
        iframe.srcdoc = document.slice(0, from) + html + document.slice(to);
    }, body);
}

/** How often the parent resizes the frame in the next `ms`, and to what. */
async function resizes(page: Page, ms: number): Promise<string[]> {
    return frame(page).evaluate(async (element, wait) => {
        const iframe = element as HTMLIFrameElement;
        const seen: string[] = [];
        const observer = new MutationObserver(() => seen.push(iframe.style.height));

        observer.observe(iframe, { attributes: true, attributeFilter: ["style"] });
        await new Promise((resolve) => setTimeout(resolve, wait));
        observer.disconnect();

        return seen;
    }, ms);
}

/** The frame's own viewport, with and without what its scrollbars take. */
async function viewport(page: Page) {
    return frame(page).contentFrame().locator("body").evaluate(() => ({
        innerWidth: window.innerWidth,
        innerHeight: window.innerHeight,
        clientWidth: document.documentElement.clientWidth,
        clientHeight: document.documentElement.clientHeight,
        scrollHeight: document.documentElement.scrollHeight,
    }));
}

test("a mail a little wider than the frame comes to rest", async ({ page }) => {
    await openMessage(page);

    // Two boxes that share a line at the frame's width and not at a
    // scrollbar's width less, over a table ten pixels wider than the frame:
    // the drugstore mail, reduced to what made it flicker. The wrap adds 20px,
    // between one and two scrollbars' worth, which is the window the loop
    // needs. The pane's own scrollbar (6px) comes and goes with the frame's
    // height, so the boxes are fitted with that much to spare.
    const width = (await frame(page).boundingBox())?.width ?? 0;
    const half = Math.floor((width - 6) / 2);

    await showBody(page, `
        <div style="font-size:0;line-height:0">
            <span style="display:inline-block;width:${half}px;height:20px"></span><span style="display:inline-block;width:${half}px;height:20px"></span>
        </div>
        <div style="height:700px"></div>
        <table style="width:100%;margin:0 0 0 10px;border-collapse:collapse" cellspacing="0" cellpadding="0">
            <tr><td style="height:40px">signature</td></tr>
        </table>
    `);

    // Ten pixels too wide, so it is shown a hair under full size (FORK.md 33).
    await expect.poll(async () => (await frame(page).boundingBox())?.height ?? 0).toBeGreaterThan(CONTENT_HEIGHT * 0.95);

    // At rest. Before the fix this was some sixty resizes a second.
    expect(await resizes(page, 1000)).toEqual([]);

    // And at rest in the right place: the frame's viewport has given nothing
    // to a scrollbar, so the boxes share their line, and the frame is no
    // taller than the content.
    const view = await viewport(page);

    expect(view.clientWidth).toBe(view.innerWidth);
    expect(view.clientHeight).toBe(view.innerHeight);
    expect(view.scrollHeight).toBe(view.innerHeight);
    expect(view.innerHeight).toBeLessThanOrEqual(CONTENT_HEIGHT + 20);
});

test("a mail wider than the frame is shrunk to fit it", async ({ page }) => {
    await openMessage(page);

    // A newsletter: one table of a fixed width, here 62px more than the frame
    // has, on a page colour of its own, and a line of text outside it.
    const width = Math.round((await frame(page).boundingBox())?.width ?? 0);

    await showBody(page, `
        <div id="page" style="background:#eee;padding:10px 0">
            <table id="design" style="width:${width + 62}px;border-collapse:collapse"><tr><td style="height:300px">newsletter</td></tr></table>
        </div>
        <p>Outside the table.</p>
    `);

    const body = frame(page).contentFrame().locator("body");

    await expect(body.locator("[data-plmail-fit]")).toBeAttached();
    expect(await resizes(page, 600)).toEqual([]);

    const fitted = await body.evaluate((element) => {
        const sheet = element.querySelector("[data-plmail-fit]") as HTMLElement;

        return {
            zoom: Number(sheet.style.zoom),
            overflow: element.scrollWidth - element.clientWidth,
            design: document.getElementById("design")!.getBoundingClientRect().right,
            page: document.getElementById("page")!.getBoundingClientRect().right,
            inner: window.innerWidth,
        };
    });

    // Scaled by frame over content, to the edge and not past it, and the
    // page colour goes as far as the table does.
    expect(fitted.zoom).toBeGreaterThan(0.85);
    expect(fitted.zoom).toBeLessThan(1);
    expect(fitted.overflow).toBe(0);
    expect(fitted.design).toBeLessThanOrEqual(fitted.inner + 0.5);
    expect(fitted.design).toBeGreaterThan(fitted.inner - 2);
    expect(fitted.page).toBeGreaterThan(fitted.inner - 2);

    // The frame is as tall as the shrunk mail: nothing cut off, nothing to
    // scroll, no scrollbar of the frame's own.
    const view = await viewport(page);

    expect(view.clientWidth).toBe(view.innerWidth);
    expect(view.clientHeight).toBe(view.innerHeight);
    expect(view.scrollHeight).toBe(view.innerHeight);
});

test("a mail that fits is left as it is", async ({ page }) => {
    await openMessage(page);

    await showBody(page, `<p>Just a few words.</p><table style="width:100%"><tr><td>a table as wide as the frame</td></tr></table>`);

    const body = frame(page).contentFrame().locator("body");

    await expect(body.locator("table")).toBeAttached();
    await expect.poll(async () => (await frame(page).boundingBox())?.height ?? 0).toBeLessThan(400);
    await expect(body.locator("[data-plmail-fit]")).toHaveCount(0);
});

test("a table more than twice the frame's width is halved and scrolls sideways", async ({ page }) => {
    await openMessage(page);

    await showBody(page, `
        <p>Before the table.</p>
        <table style="width:2400px;border-collapse:collapse"><tr><td style="height:60px">wide</td><td id="far">far</td></tr></table>
        <p>After the table.</p>
    `);

    const body = frame(page).contentFrame().locator("body");

    await expect(body.locator("#far")).toBeAttached();
    await expect.poll(async () => (await frame(page).boundingBox())?.height ?? 0).toBeGreaterThan(80);
    expect(await resizes(page, 500)).toEqual([]);

    // Not smaller than half: from there the sheet scrolls, not the frame, and
    // the far cell can be brought into view.
    const scrolled = await body.evaluate((element) => {
        element.scrollLeft = 5000;

        return {
            zoom: Number((element.querySelector("[data-plmail-fit]") as HTMLElement).style.zoom),
            left: element.scrollLeft,
            far: document.getElementById("far")!.getBoundingClientRect().right,
        };
    });

    expect(scrolled.zoom).toBe(0.5);
    expect(scrolled.left).toBeGreaterThan(100);
    expect(scrolled.far).toBeLessThanOrEqual((await viewport(page)).innerWidth + 1);

    // Nothing of the message is below the frame's edge.
    const view = await viewport(page);

    expect(view.scrollHeight).toBe(view.innerHeight);
});

/**
 * FORK (FORK.md 38): a line of no height whose letters hang below it.
 *
 * Newsletters end with Gmail's no-wrap trick, a row of non-breaking spaces at
 * `line-height: 0`. The line is nothing tall, the letters are not, and their
 * lower half stood 8px out of the bottom of <body>. Since FORK.md 32 <body> is
 * the box that scrolls, so it scrolled those 8px with a scrollbar of its own
 * beside the pane's — a Netflix mail did exactly that.
 */
test("letters hanging below a line of no height give the mail no scrollbar", async ({ page }) => {
    await openMessage(page);

    await showBody(page, `
        <table style="width:100%;background:#e5e5e5"><tr><td style="height:500px">newsletter</td></tr></table>
        <div style="line-height:0">${"&nbsp; ".repeat(30)}</div>
    `);

    const body = frame(page).contentFrame().locator("body");

    await expect(body.locator("table")).toBeAttached();
    await expect.poll(async () => (await frame(page).boundingBox())?.height ?? 0).toBeGreaterThan(450);
    expect(await resizes(page, 500)).toEqual([]);

    const box = await body.evaluate((element) => ({
        clientWidth: element.clientWidth,
        offsetWidth: element.offsetWidth,
        offsetHeight: element.offsetHeight,
        innerHeight: window.innerHeight,
    }));

    // No vertical scrollbar in the body, and the frame is the body's height:
    // no strip of the sheet's white under the mail's own colour.
    expect(box.clientWidth).toBe(box.offsetWidth);
    expect(box.innerHeight).toBe(box.offsetHeight);
});
