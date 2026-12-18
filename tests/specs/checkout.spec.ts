import { test, expect } from "@playwright/test";
import {
	takeScreenshot,
	scaleDown,
	delay,
	greaterOrEqualsThan,
	doWithRetry,
} from "../helpers/utils";
import {
	addToCartButtonName,
	goToProduct,
	goToCart,
	fillBlocksCheckout,
	selectAndProceed,
	goThroughPaymentPage,
	startExpress,
	confirmOrder,
	blocksPlaceOrderButtonLocator,
	addCurrentProductToCart,
	checkAddressInvalidation,
	checkAmountInvalidation,
	checkCompanyInvalidation,
} from "../helpers/common";
import { PaymentTypes } from "../helpers/types";
import { setProductStock, isWpEnvCliAvailable, WP_ENV_CLI_SKIP_REASON } from "../api/woocommerce-api";
import { waitForPaymentRedirect } from "../api/payment-api";

const LAST_STOCK_SKU = "lastone";

test.beforeEach(scaleDown);
test.afterEach(takeScreenshot);

test.describe("go through blocks checkout @installment", () => {
	test("blocksCheckoutInstallments", async ({ page }) => {
		await goToProduct(page);

		await addCurrentProductToCart(page);

		await fillBlocksCheckout(page);

		await selectAndProceed({
			page: page,
			paymentType: PaymentTypes.INSTALLMENT,
		});

		await goThroughPaymentPage({
			page: page,
			paymentType: PaymentTypes.INSTALLMENT,
		});
		await confirmOrder({
			page: page,
			paymentType: PaymentTypes.INSTALLMENT,
		});
	});
});

test.describe("blocks checkout after the session lost the token @installment", () => {
	test("blocksCheckoutInstallmentsWithLostSessionToken", async ({ page, baseURL }) => {
		await goToProduct(page);

		await addCurrentProductToCart(page);

		await fillBlocksCheckout(page);

		await selectAndProceed({
			page: page,
			paymentType: PaymentTypes.INSTALLMENT,
		});

		await waitForPaymentRedirect(page);

		// A background push of the blocks checkout can overlap the order request and save a session
		// copy from before the payment was started (tests/mu-plugins/easycredit-e2e-lose-session-token.php).
		// The return from the payment page has to restore the token from the order.
		await page.context().addCookies([
			{ name: "easycredit_e2e_lose_session_token", value: "1", url: baseURL },
		]);
		const response = await page.request.post(
			new URL("/?wc-ajax=easycredit_e2e_lose_session_token", baseURL).toString(),
		);
		expect(response.status()).toBe(200);
		expect((await response.json()).data).toEqual({ had_token: true });

		await goThroughPaymentPage({
			page: page,
			paymentType: PaymentTypes.INSTALLMENT,
		});
		await confirmOrder({
			page: page,
			paymentType: PaymentTypes.INSTALLMENT,
		});
	});
});

test.describe("go through blocks checkout @bill", () => {
	test("blocksCheckoutBill", async ({ page }) => {
		await goToProduct(page);

		await addCurrentProductToCart(page);

		await fillBlocksCheckout(page);

		await selectAndProceed({
			page: page,
			paymentType: PaymentTypes.BILL,
		});

		await goThroughPaymentPage({
			page: page,
			paymentType: PaymentTypes.BILL,
		});
		await confirmOrder({
			page: page,
			paymentType: PaymentTypes.BILL,
		});
	});
});

test.describe("go through @express blocks checkout @installment", () => {
	test("blocksExpressCheckoutInstallments", async ({ page }) => {
		await goToProduct(page);
		await page.getByRole("button", { name: addToCartButtonName }).first().click();

		await goToCart(page);
		await startExpress({ page, paymentType: PaymentTypes.INSTALLMENT });

		await goThroughPaymentPage({
			page: page,
			paymentType: PaymentTypes.INSTALLMENT,
			express: true,
		});
		await confirmOrder({
			page: page,
			paymentType: PaymentTypes.INSTALLMENT,
		});
	});
});

test.describe("@express checkout after a payment-method-dependent discount @installment", () => {
	test("blocksExpressCheckoutAfterPrepaymentDiscount", async ({ page, baseURL }) => {
		// tests/mu-plugins/easycredit-e2e-prepayment-discount.php gives 2 % off while prepayment
		// (or no method) is chosen. The express start has to use the amount without that discount.
		await page.context().addCookies([
			{ name: "easycredit_e2e_prepayment_discount", value: "1", url: baseURL },
		]);

		// Expensive enough to stay above the installment minimum after the discount.
		await goToProduct(page, "above5000");
		await page.getByRole("button", { name: addToCartButtonName }).first().click();

		await goToCart(page);
		await expect(page.getByText("Vorkasse-Rabatt")).toBeVisible();

		await startExpress({ page, paymentType: PaymentTypes.INSTALLMENT });

		await goThroughPaymentPage({
			page: page,
			paymentType: PaymentTypes.INSTALLMENT,
			express: true,
		});

		await expect(page.getByText("Vorkasse-Rabatt")).toHaveCount(0);
		await confirmOrder({
			page: page,
			paymentType: PaymentTypes.INSTALLMENT,
		});
	});
});

test.describe("go through @express blocks checkout @bill", () => {
	test("blocksExpressCheckoutBill", async ({ page }) => {
		await goToProduct(page);
		await page.getByRole("button", { name: addToCartButtonName }).first().click();

		await goToCart(page);

		await startExpress({ page, paymentType: PaymentTypes.BILL });

		await goThroughPaymentPage({
			page: page,
			paymentType: PaymentTypes.BILL,
			express: true,
		});
		await confirmOrder({
			page: page,
			paymentType: PaymentTypes.BILL,
		});
	});
});

test.describe("company should not be able to pay @bill @installment", () => {
	test("companyBlocked", async ({ page }) => {
		test.skip(!greaterOrEqualsThan("9.6.0"), "Requires WooCommerce 9.6.0+");

		await goToProduct(page);

		await addCurrentProductToCart(page);

		await page.goto("index.php/checkout/");
		await fillBlocksCheckout(page);

		const companyField = page.getByRole("textbox", { name: /Unternehmen|Firma/i });
		await companyField.fill("Test GmbH");
		await companyField.blur();

		await expect(page.locator("easycredit-checkout")).toHaveAttribute(
			"alert",
			/nur für Privatpersonen möglich/i
		);
	});
});

test.describe("amount change should invalidate payment @installment", () => {
	test("checkoutAmountChange", async ({ page }) => {
		await goToProduct(page);

		await addCurrentProductToCart(page);

		await page.goto("index.php/checkout/");
		await fillBlocksCheckout(page);

		await selectAndProceed({ page, paymentType: PaymentTypes.INSTALLMENT });

		await goThroughPaymentPage({
			page: page,
			paymentType: PaymentTypes.INSTALLMENT,
		});

		await checkAmountInvalidation(page);
	});
});

test.describe("address change should invalidate payment @installment", () => {
	test("checkoutAddressChange", async ({ page }) => {
		await goToProduct(page);

		await addCurrentProductToCart(page);

		await page.goto("index.php/checkout/");
		await fillBlocksCheckout(page);

		await selectAndProceed({ page, paymentType: PaymentTypes.INSTALLMENT });

		await goThroughPaymentPage({
			page: page,
			paymentType: PaymentTypes.INSTALLMENT,
		});

		await checkAddressInvalidation(page);
	});
});

test.describe("company change should invalidate payment @installment", () => {
	test("checkoutCompanyChange", async ({ page }) => {
		test.skip(!greaterOrEqualsThan("9.6.0"), "Requires WooCommerce 9.6.0+");

		await goToProduct(page);

		await addCurrentProductToCart(page);

		await page.goto("index.php/checkout/");
		await fillBlocksCheckout(page);

		await selectAndProceed({ page, paymentType: PaymentTypes.INSTALLMENT });

		await goThroughPaymentPage({
			page: page,
			paymentType: PaymentTypes.INSTALLMENT,
		});

		await checkCompanyInvalidation(page);
	});
});

test.describe("address change should invalidate payment @express", () => {
	test("expressCheckoutAddressChange", async ({ page }) => {
		await goToProduct(page);

		await startExpress({ page, paymentType: PaymentTypes.INSTALLMENT });

		await goThroughPaymentPage({
			page: page,
			paymentType: PaymentTypes.INSTALLMENT,
			express: true,
		});

		await checkAddressInvalidation(page);
	});
});

test.describe("amount change should invalidate payment @express", () => {
	test("expressCheckoutAmountChange", async ({ page }) => {
		await goToProduct(page);

		await startExpress({ page, paymentType: PaymentTypes.INSTALLMENT });

		await goThroughPaymentPage({
			page: page,
			paymentType: PaymentTypes.INSTALLMENT,
			express: true,
		});

		await checkAmountInvalidation(page);
	});
});

test.describe("shipping address must equal billing address for easyCredit", () => {
	test("blocksCheckoutShippingDiffersFromBillingShowsError", async ({ page }) => {
		await goToProduct(page);

		await addCurrentProductToCart(page);

		await page.goto("index.php/checkout/");

		await fillBlocksCheckout(page);

		const billingFields = page.locator("#billing-fields");

		await doWithRetry(async () => {
			const sameAsBillingCheckbox = page.getByLabel(
				"Gleiche Adresse als Rechnungsadresse verwenden"
			);
			await sameAsBillingCheckbox.setChecked(false);
			await expect(billingFields).toBeVisible();
		});

		await fillBlocksCheckout(page, billingFields);

		await billingFields
			.getByRole("textbox", { name: "Postleitzahl" })
			.fill("12345");

		await expect(page.locator("body")).toContainText(
			"Zur Zahlung mit easyCredit muss die Rechnungsadresse mit der Lieferadresse übereinstimmen."
		);
	});
});

test.describe("product below amount constraint should not be buyable @bill @installment", () => {
	test("productBelowAmountConstraints", async ({ page }) => {
		await goToProduct(page, "below50");
		await addCurrentProductToCart(page);

		await page.goto("index.php/checkout/");
		await fillBlocksCheckout(page);

		for (let paymentType of [PaymentTypes.BILL, PaymentTypes.INSTALLMENT]) {
			await page
				.locator(`easycredit-checkout-label[payment-type=${paymentType}]`)
				.click();
			await expect(
				page.locator(`easycredit-checkout[payment-type=${paymentType}]`)
			).toContainText("liegt außerhalb der zulässigen Beträge");
		}
	});
});

test.describe("product above amount constraint should not be buyable @bill @installment", () => {
	test("productAboveAmountConstraints", async ({ page }) => {
		await goToProduct(page, "above10000");
		await addCurrentProductToCart(page);

		await page.goto("index.php/checkout/");
		await fillBlocksCheckout(page);

		for (let paymentType of [PaymentTypes.BILL, PaymentTypes.INSTALLMENT]) {
			await page
				.locator(`easycredit-checkout-label[payment-type=${paymentType}]`)
				.click();
			await expect(
				page.locator(`easycredit-checkout[payment-type=${paymentType}]`)
			).toContainText("liegt außerhalb der zulässigen Beträge");
		}
	});
});

test.describe("last item in stock can be purchased @installment", () => {
	test.beforeEach(() => {
		test.skip(!isWpEnvCliAvailable(), WP_ENV_CLI_SKIP_REASON);
		setProductStock(LAST_STOCK_SKU, 1);
	});

	test("lastStockItemInstallmentCheckout", async ({ page }) => {
		await goToProduct(page, LAST_STOCK_SKU);
		await addCurrentProductToCart(page);
		await fillBlocksCheckout(page);

		await selectAndProceed({
			page,
			paymentType: PaymentTypes.INSTALLMENT,
		});

		await expect(page.locator("body")).not.toContainText(
			"ist ausverkauft und kann nicht gekauft werden"
		);

		await goThroughPaymentPage({
			page,
			paymentType: PaymentTypes.INSTALLMENT,
		});

		await confirmOrder({
			page,
			paymentType: PaymentTypes.INSTALLMENT,
		});
	});
});

test.describe("order without authorization should not be possible", () => {
	test("orderWithoutAuthorizationRestricted", async ({ page }) => {
		await goToProduct(page);
		await addCurrentProductToCart(page);

		await page.goto("index.php/checkout/");
		await fillBlocksCheckout(page);

		await selectAndProceed({
			page,
			paymentType: PaymentTypes.INSTALLMENT,
			selectOnly: true,
		});

		await delay(1000);

		await blocksPlaceOrderButtonLocator(page).click();
		await page.getByRole("button", { name: "Akzeptieren" }).click({ force: true });

		await expect(page.locator("body")).toContainText("Weiter");
	});
});
