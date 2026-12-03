/// <reference types="cypress" />

describe("KOMOJU for WooCommerce: Refunded webhook", () => {
  beforeEach(() => {
    cy.installWordpress();
    cy.signinToWordpress().then(() => {
      cy.installWooCommerce();
      cy.installKomoju();
      cy.configureKomojuWebhooks();
    });
  });

  it("sets an order as a refunded based on incoming refunded webhook", () => {
    cy.createOrder({ gateway: 'komoju_credit_card' }).then(orderId => {
      cy.postKomojuWebhook({
          id: "dummy",
          type: "payment.refunded",
          resource: "event",
          data: {
            id: "dummy",
            resource: "payment",
            status: "refunded",
            amount: 1200,
            tax: 0,
            customer: null,
            payment_deadline: "2023-02-19T14:59:59Z",
            payment_details: {
              type: "credit_card",
              email: "dummy@dummy.com",
              brand: "master",
              last_four_digits: "3795",
              month: 9,
              year: 2024,
            },
            payment_method_fee: 0,
            total: 1200,
            currency: "USD",
            description: null,
            captured_at: "2023-02-17T11:57:05Z",
            external_order_num: `WC-${orderId}-A49R0D`, // <---- the order id
            metadata: {
              woocommerce_order_id: orderId,
            },
            created_at: "2023-02-17T11:57:01Z",
            amount_refunded: 1200,
            locale: "ja",
            session: "dummy",
            customer_family_name: null,
            customer_given_name: null,
            mcc: null,
            statement_descriptor: null,
            refunds: [
              {
                id: "dummy",
                resource: "refund",
                amount: 1200,
                currency: "USD",
                payment: "dummy",
                description: "Bulk Chargeback 2023-08-28",
                created_at: "2023-08-28T02:13:46Z",
                chargeback: true,
              },
            ],
            refund_requests: [],
          },
          created_at: "2023-08-28T02:13:48Z",
          reason: null,
      }).its('status').should('eq', 200);
      cy.visit(`/wp-admin/post.php?post=${orderId}&action=edit`);
      cy.get('#woocommerce-order-notes').should('include.text', 'Payment refunded via IPN.');
      cy.get('#order_status').should('have.value', 'wc-refunded');
    });
  });
});
