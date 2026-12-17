/// <reference types="cypress" />

/** Expiry and cancellation must only affect the order's current payment attempt. */
describe("KOMOJU for WooCommerce: Expired webhook", () => {
  // `session` matches the order's komoju_session_id.
  // `metadata.woocommerce_order_id` is the internal order ID.
  const expiredPayload = (orderId, sessionId, overrides = {}) => ({
    id: "evt_expired_test",
    type: "payment.expired",
    resource: "event",
    data: {
      id: "pay_expired_test_123",
      resource: "payment",
      status: "expired",
      amount: 1200,
      tax: 0,
      customer: null,
      payment_deadline: "2023-02-19T14:59:59Z",
      payment_details: {
        type: "konbini",
        email: "dummy@dummy.com",
        store: "family-mart",
      },
      payment_method_fee: 0,
      total: 1200,
      currency: "JPY",
      description: null,
      captured_at: null,
      external_order_num: `WC-${orderId}-A49R0D`,
      metadata: { woocommerce_order_id: String(orderId) },
      created_at: "2023-02-17T11:57:01Z",
      amount_refunded: 0,
      locale: "ja",
      session: sessionId,
      customer_family_name: null,
      customer_given_name: null,
      mcc: null,
      statement_descriptor: null,
      refunds: [],
      refund_requests: [],
      ...overrides,
    },
    created_at: "2023-08-28T02:13:48Z",
    reason: null,
  });

  const placeKonbiniOrder = () => {
    const sessionId = 'session_expiry_test';
    return cy.task('wordpressFixture', {
      action: 'createOrder',
      gateway: 'komoju_konbini',
      sessionId,
      currency: 'JPY',
      total: 1200,
    }, { log: false }).then(orderId => ({ orderId, sessionId }));
  };

  beforeEach(() => {
    cy.installWordpress();
    cy.signinToWordpress().then(() => {
      cy.installWooCommerce();
      cy.installKomoju();
      cy.configureKomojuWebhooks();
    });
  });

  it("cancels a pending order when its payment expires", () => {
    placeKonbiniOrder().then(({ orderId, sessionId }) => {
      cy.postKomojuWebhook(expiredPayload(orderId, sessionId)).its('status').should('eq', 200);

      cy.visit(`/wp-admin/post.php?post=${orderId}&action=edit`);
      cy.get('#order_status').should('have.value', 'wc-cancelled');
      cy.get('#woocommerce-order-notes').should('include.text', 'Payment expired via IPN.');
    });
  });

  it("cancels a pending order when the payment is cancelled on KOMOJU", () => {
    placeKonbiniOrder().then(({ orderId, sessionId }) => {
      const body = expiredPayload(orderId, sessionId, { status: 'cancelled' });
      body.type = 'payment.cancelled';

      cy.postKomojuWebhook(body).its('status').should('eq', 200);

      cy.visit(`/wp-admin/post.php?post=${orderId}&action=edit`);
      cy.get('#order_status').should('have.value', 'wc-cancelled');
      cy.get('#woocommerce-order-notes').should('include.text', 'Payment cancelled via IPN.');
    });
  });

  it("ignores an expiry from a superseded payment attempt", () => {
    placeKonbiniOrder().then(({ orderId, sessionId }) => {
      cy.postKomojuWebhook(expiredPayload(orderId, `${sessionId}_stale`)).its('status').should('eq', 200);

      cy.visit(`/wp-admin/post.php?post=${orderId}&action=edit`);
      cy.get('#order_status').should('not.have.value', 'wc-cancelled');
      cy.get('#woocommerce-order-notes').should('not.include.text', 'Payment expired via IPN.');
    });
  });

});
