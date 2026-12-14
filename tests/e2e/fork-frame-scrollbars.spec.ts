import { test, expect } from "./support/test";
import type { Locator, Page } from "@playwright/test";
import { mailRow, seed } from "./support/config";

/**
 * FORK (FORK.md 32): the reading frame has no scrollbars of its own.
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

    await expect.poll(async () => (await frame(page).boundingBox())?.height ?? 0).toBeGreaterThanOrEqual(CONTENT_HEIGHT);

    // At rest. Before the fix this was some sixty resizes a second.
    expect(await resizes(page, 1000)).toEqual([]);

    // And at rest in the right place: the frame's viewport has given nothing
    // to a scrollbar, so the boxes share their line, and the frame is the
    // content plus at most the bar the table scrolls with.
    const view = await viewport(page);

    expect(view.clientWidth).toBe(view.innerWidth);
    expect(view.clientHeight).toBe(view.innerHeight);
    expect(view.scrollHeight).toBe(view.innerHeight);
    expect(view.innerHeight).toBeLessThanOrEqual(CONTENT_HEIGHT + 20);
});

test("a table far wider than the frame still scrolls sideways", async ({ page }) => {
    await openMessage(page);

    await showBody(page, `
        <p>Before the table.</p>
        <table style="width:2400px;border-collapse:collapse"><tr><td style="height:60px">wide</td><td id="far">far</td></tr></table>
        <p>After the table.</p>
    `);

    const body = frame(page).contentFrame().locator("body");

    await expect(body.locator("#far")).toBeAttached();
    await expect.poll(async () => (await frame(page).boundingBox())?.height ?? 0).toBeGreaterThan(100);
    expect(await resizes(page, 500)).toEqual([]);

    // The sheet scrolls, not the frame: the far cell can be brought into view.
    const scrolled = await body.evaluate((element) => {
        element.scrollLeft = 5000;

        return { left: element.scrollLeft, far: document.getElementById("far")!.getBoundingClientRect().right };
    });

    expect(scrolled.left).toBeGreaterThan(1000);
    expect(scrolled.far).toBeLessThanOrEqual((await viewport(page)).innerWidth + 1);

    // Nothing of the message is below the frame's edge.
    const view = await viewport(page);

    expect(view.scrollHeight).toBe(view.innerHeight);
});
