/// <reference types="cypress" />

describe('KOMOJU for WooCommerce: Admin', () => {
  before(() => {
    cy.installWordpress();
    cy.signinToWordpress().then(() => {
      cy.installWooCommerce();
      cy.installKomoju();
    });
  });

  beforeEach(() => {
    cy.signinToWordpress()
  })

  it('lets me add and remove specialized payment gateways', () => {
    cy.setupKomoju(['konbini', 'credit_card']);
    cy.clickPaymentTab();

    cy.contains('KOMOJU - Konbini');
    cy.contains('KOMOJU - Credit Card');

    cy.setupKomoju(['paypay']);
    cy.clickPaymentTab();

    cy.contains('KOMOJU - PayPay');
  })

  it('LINE pay should not exist', () => {
    cy.setupKomoju(['konbini', 'credit_card']);
    cy.clickPaymentTab();

    cy.contains('KOMOJU - Konbini');
    cy.contains('KOMOJU - Credit Card');

    cy.setupKomoju(['paypay', 'linepay']);
    cy.clickPaymentTab();

    cy.contains('KOMOJU - PayPay')
    cy.contains('KOMOJU - LINE Pay').should('not.exist');
  });

  it('lets me change the KOMOJU endpoint', () => {
    cy.visit('/wp-admin/admin.php?page=wc-settings&tab=komoju_settings&section=api_settings');

    // "Edit" only shows while the endpoint is default; otherwise it's enabled.
    cy.get('.komoju-endpoint-komoju_woocommerce_api_endpoint').then($td => {
      const $edit = $td.find('.komoju-endpoint-edit');
      if ($edit.length > 0) { cy.wrap($edit).click(); }
    });
    cy.get('#komoju_woocommerce_api_endpoint').should('not.be.disabled').clear().type('https://example.com');
    cy.contains('Save changes').should('not.be.disabled').click();

    cy.contains('Payment methods').click();
    cy.get('#mainform').should('include.text', 'Failed to connect to KOMOJU. Please ensure the correct secret key is set by reconnecting via the "Reconnect with KOMOJU" button above.');
    cy.contains('API settings').click();

    cy.get('#komoju_woocommerce_api_endpoint').should('not.be.disabled').clear().type('https://komoju.com');
    cy.contains('Save changes').should('not.be.disabled').click();

    cy.contains('Payment methods').click();
    cy.get('#mainform').should('not.include.text', 'Failed to connect to KOMOJU. Please ensure the correct secret key is set by reconnecting via the "Reconnect with KOMOJU" button above.');
  })

});
