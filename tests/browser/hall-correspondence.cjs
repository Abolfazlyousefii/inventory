const { chromium } = require(process.env.PLAYWRIGHT_MODULE || "playwright");
const fs = require("fs"),
    path = require("path"),
    assert = require("assert");
(async () => {
    const browser = await chromium.launch({
            headless: true,
            channel: "chrome",
        }),
        page = await browser.newPage({
            viewport: { width: 1600, height: 1000 },
        }),
        errors = [],
        requests = [];
    page.on("pageerror", (e) => errors.push(String(e)));
    let fail = false,
        unauthorized = false,
        orderRequests = 0;
    await page.route("https://hall.test/**", async (route) => {
        const u = new URL(route.request().url()),
            p = u.pathname;
        if (p === "/hall")
            return route.fulfill({
                contentType: "text/html",
                body: fs
                    .readFileSync("tmp/hall-letters.html", "utf8")
                    .replace(
                        /https?:\/\/localhost(?::\d+)?/g,
                        "https://hall.test",
                    ),
            });
        if (p === "/hall/unlock") return route.fulfill({ body: "Locked" });
        if (p === "/admin/cny-pricing")
            return route.fulfill({
                contentType: "text/html",
                body: '<!doctype html><html lang="fa"><head></head><body><div class="app-layout"><aside class="app-sidebar">ERP sidebar</aside><div class="app-main-shell"><header class="app-topbar">ERP topbar</header><main class="app-content"><h1 id="cny-embed-fixture">مدیریت قیمت یوان</h1></main></div></div></body></html>',
            });
        if (p === "/hall/data") {
            orderRequests++;
            return route.fulfill({
                json: JSON.parse(
                    fs.readFileSync("storage/logs/hall-browser-state.json"),
                ),
            });
        }
        if (p === "/hall/correspondence") {
            requests.push(u.search);
            if (unauthorized) return route.fulfill({ status: 403, json: {} });
            if (fail) return route.fulfill({ status: 500, json: {} });
            const name = u.searchParams.get("q")
                ? "empty"
                : u.searchParams.get("page") === "2"
                  ? "page2"
                  : u.searchParams.get("status") === "closed"
                    ? "closed"
                    : u.searchParams.get("priority") === "urgent"
                      ? "urgent"
                      : "default";
            return route.fulfill({
                json: JSON.parse(
                    fs.readFileSync("tmp/hall-letters-" + name + ".json"),
                ),
            });
        }
        if (p.match(/^\/hall\/correspondence\/\d+\/history$/))
            return route.fulfill({
                json: JSON.parse(
                    fs.readFileSync(
                        "tmp/hall-history-" +
                            (u.searchParams.get("page") || 1) +
                            ".json",
                    ),
                ),
            });
        const f = path.join(process.cwd(), "public", decodeURIComponent(p));
        if (fs.existsSync(f) && fs.statSync(f).isFile())
            return route.fulfill({ path: f });
        return route.fulfill({ status: 404, body: "" });
    });
    await page.goto("https://hall.test/hall");
    await page.locator(".order-card").first().waitFor();
    assert.equal(requests.length, 0);
    await page.locator("#hall-tab-letters").click();
    await page.locator(".distribution-row").first().waitFor();
    assert.equal(await page.locator("#letters-list").isVisible(), false);
    assert.equal(await page.locator(".attention-panel").isVisible(), false);
    const fonts = await page
        .locator(".owner-row-heading")
        .first()
        .evaluate((e) => ({
            size: parseFloat(getComputedStyle(e).fontSize),
            weight: Number(getComputedStyle(e).fontWeight),
            family: getComputedStyle(e).fontFamily,
        }));
    assert(
        fonts.size >= 17 &&
            fonts.weight >= 700 &&
            fonts.family.includes("Vazirmatn"),
        "TV readable typography",
    );
    assert.equal(await page.locator("#letters-donut-total").innerText(), "۲۳");
    await page.locator('[data-letter-filter="closed"]').click();
    await page.locator(".letters-empty").waitFor();
    assert(requests.at(-1).includes("status=closed"));
    assert.equal(await page.locator("#letters-donut-total").innerText(), "۲۳");
    await page.locator("#letters-show-overview").click();
    await page.screenshot({ path: "tmp/hall-overview-desktop.png" });
    await page.setViewportSize({ width: 1920, height: 850 });
    await page.screenshot({ path: "tmp/hall-overview-tv.png" });
    assert(
        await page
            .locator(".owners-panel")
            .evaluate((e) => e.getBoundingClientRect().bottom <= innerHeight),
        "eight owners fit TV viewport: " +
            JSON.stringify(
                await page
                    .locator(".owners-panel")
                    .evaluate((e) => ({
                        bottom: e.getBoundingClientRect().bottom,
                        top: e.getBoundingClientRect().top,
                        height: e.clientHeight,
                        rows: [...e.querySelectorAll(".owner-row")].map(
                            (r) => r.clientHeight,
                        ),
                    })),
            ),
    );
    await page.setViewportSize({ width: 1600, height: 1000 });
    assert.equal(await page.locator("#hall-orders-panel").isVisible(), false);
    const ordersBefore = orderRequests,
        lettersBefore = requests.length;
    await page.waitForTimeout(16000);
    assert.equal(orderRequests, ordersBefore, "hidden order tab must not poll");
    assert(requests.length > lettersBefore, "active letter tab must refresh");
    await page.locator(".owner-row").first().click();
    await page.locator(".letter-card").first().waitFor();
    assert(requests.at(-1).includes("owner="));
    await page.locator("#letters-show-overview").click();
    for (const width of [1280, 1024]) {
        await page.setViewportSize({ width, height: 800 });
        await page.screenshot({ path: "tmp/hall-overview-" + width + ".png" });
        assert(
            await page.evaluate(
                () => document.documentElement.scrollWidth <= innerWidth + 1,
            ),
            "overflow at " + width,
        );
    }
    await page.locator("#letters-show-followup").click();
    assert.equal(await page.locator(".distribution-panel").isVisible(), false);
    assert.equal(await page.locator(".attention-panel").isVisible(), true);
    await page.screenshot({ path: "tmp/hall-followup-tv.png" });
    await page.locator(".overview-letter").first().click();
    await page.locator(".letter-flow-event").first().waitFor();
    assert.equal(await page.locator(".letter-flow-event").count(), 20);
    await page.locator("#letter-flow-more").click();
    await page.waitForFunction(
        () => document.querySelectorAll(".letter-flow-event").length === 23,
    );
    assert(!(await page.locator("body").innerText()).includes("PRIVATE-"));
    await page.locator("#letter-flow-close").click();
    await page.locator("#letters-show-list").click();
    await page.locator(".letter-card").first().waitFor();
    await page.screenshot({ path: "tmp/hall-letters-desktop.png" });
    await page.locator("#letters-next").click();
    await page.waitForFunction(
        () => document.querySelectorAll(".letter-card").length === 3,
    );
    await page.locator("#letters-search").fill("ناموجود");
    await page.locator(".letters-empty").waitFor();
    assert(requests.at(-1).includes("q="));
    await page.locator("#letters-search").fill("");
    await page.waitForFunction(
        () => document.querySelectorAll(".letter-card").length === 20,
    );
    await page.locator("#letters-priority").selectOption("urgent");
    await page.waitForFunction(
        () => document.querySelectorAll(".letter-card").length === 11,
    );
    fail = true;
    await page.locator("#letters-retry").click();
    await page.locator("#letters-error").waitFor({ state: "visible" });
    assert.equal(await page.locator(".letter-card").count(), 0);
    fail = false;
    await page.locator("#letters-retry").click();
    await page.locator(".letter-card").first().waitFor();
    await page.locator("#hall-tab-orders").click();
    assert(await page.locator("#hall-orders-panel").isVisible());
    const ordersBeforeCny = orderRequests;
    await page.locator("#hall-tab-cny").click();
    await page.frameLocator("#hall-cny-frame").locator("#cny-embed-fixture").waitFor();
    await page.frameLocator("#hall-cny-frame").locator("#hall-cny-embedded-style").waitFor();
    const embeddedChrome = await page.locator("#hall-cny-frame").evaluate((frame) => {
        const doc = frame.contentDocument;
        return {
            sidebar: getComputedStyle(doc.querySelector(".app-sidebar")).display,
            topbar: getComputedStyle(doc.querySelector(".app-topbar")).display,
            mainWidth: doc.querySelector(".app-main-shell").getBoundingClientRect().width,
            bodyWidth: doc.body.getBoundingClientRect().width,
        };
    });
    assert.equal(embeddedChrome.sidebar, "none", "embedded CNY must not show the ERP sidebar");
    assert.equal(embeddedChrome.topbar, "none", "embedded CNY must not show the ERP topbar");
    assert(embeddedChrome.mainWidth >= embeddedChrome.bodyWidth - 1, "embedded CNY content must use the full iframe width");
    assert.equal(await page.locator("#hall-orders-panel").isVisible(), false);
    assert.equal(await page.locator("#hall-letters-panel").isVisible(), false);
    assert.equal(await page.locator("#hall-cny-panel").isVisible(), true);
    assert.equal(orderRequests, ordersBeforeCny, "order polling must pause while CNY tab is active");
    await page.locator("#hall-tab-letters").click();
    await page.locator(".letter-card").first().waitFor();
    await page.locator("#letters-show-overview").click();
    await page.setViewportSize({ width: 390, height: 844 });
    await page.screenshot({
        path: "tmp/hall-letters-mobile.png",
        fullPage: true,
    });
    assert(
        await page.evaluate(
            () => document.documentElement.scrollWidth <= innerWidth + 1,
        ),
        "mobile overflow",
    );
    unauthorized = true;
    await page.locator("#letters-retry").click();
    await page.waitForURL("**/hall/unlock");
    assert.deepEqual(errors, []);
    console.log(
        "PASS: tabs, lazy loading, 20+3 pagination, history, filters, empty, retry, responsive, private data, lock; requests=" +
            requests.length,
    );
    await browser.close();
})().catch((e) => {
    console.error(e);
    process.exit(1);
});
