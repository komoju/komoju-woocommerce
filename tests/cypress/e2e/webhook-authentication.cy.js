/// <reference types="cypress" />

describe('KOMOJU for WooCommerce: Webhook authentication', () => {
  const optionNames = [
    'komoju_woocommerce_secret_key',
    'komoju_woocommerce_publishable_key',
    'komoju_woocommerce_webhook_secret',
    'komoju_woocommerce_nonce',
    'komoju_woocommerce_connected_merchant_name',
    'komoju_woocommerce_just_connected_merchant_name',
    'komoju_woocommerce_payment_types',
    'komoju_woocommerce_payment_methods',
    'komoju_woocommerce_invoice_prefix',
    'komoju_woocommerce_ipn_async',
    'woocommerce_komoju_settings',
  ];
  const fixture = input => cy.task('wordpressFixture', input, { log: false });
  const readOptions = () => fixture({ action: 'getOptions', names: optionNames });
  const setOptions = options => fixture({ action: 'setOptions', options });
  const readOrder = orderId => fixture({ action: 'getOrder', orderId });
  let originalOptions;
  let orderIds = [];

  const createOrder = (gateway = 'komoju_credit_card') =>
    fixture({ action: 'createOrder', gateway }).then(orderId => {
      orderIds.push(orderId);
      return orderId;
    });

  const payload = (orderId, status = 'captured') => ({
    id: `event_${orderId}_${status}`,
    type: `payment.${status}`,
    resource: 'event',
    data: {
      id: `payment_${orderId}`,
      resource: 'payment',
      status,
      amount: 1200,
      tax: 0,
      total: 1200,
      currency: 'USD',
      payment_method_fee: 0,
      amount_refunded: status === 'refunded' ? 1200 : 0,
      payment_details: { type: 'credit_card', email: 'customer@example.com' },
      external_order_num: `WC-${orderId}-A49R0D`,
      metadata: { woocommerce_order_id: orderId },
      session: 'session_webhook_test',
      description: 'Webhook test 日本語',
    },
  });

  const expectUnchanged = (orderId, before) =>
    readOrder(orderId).should('deep.equal', before);

  before(() => {
    cy.installWordpress();
    cy.signinToWordpress();
    cy.installWooCommerce();
    cy.installKomoju();
    readOptions().then(options => { originalOptions = options; });
  });

  beforeEach(() => {
    orderIds = [];
    cy.clearAllCookies();
    setOptions({
      komoju_woocommerce_secret_key: null,
      komoju_woocommerce_publishable_key: null,
      komoju_woocommerce_webhook_secret: 'test_webhook_secret',
      komoju_woocommerce_nonce: null,
      komoju_woocommerce_connected_merchant_name: null,
      komoju_woocommerce_just_connected_merchant_name: null,
      komoju_woocommerce_payment_types: [],
      komoju_woocommerce_payment_methods: [],
      komoju_woocommerce_invoice_prefix: 'WC-',
      komoju_woocommerce_ipn_async: 'no',
      woocommerce_komoju_settings: {},
    });
  });

  afterEach(() => {
    fixture({ action: 'deleteOrders', orderIds });
  });

  after(() => {
    if (originalOptions) setOptions(originalOptions);
  });

  [
    { name: 'absent', value: null, legacy: {}, secret: '' },
    { name: 'empty', value: '', legacy: { webhookSecretToken: '' }, secret: '' },
    { name: 'whitespace-only', value: ' \t ', legacy: {}, secret: ' \t ' },
  ].forEach(({ name, value, legacy, secret }) => {
    it(`rejects all signatures when the effective webhook secret is ${name}`, () => {
      setOptions({
        komoju_woocommerce_webhook_secret: value,
        woocommerce_komoju_settings: legacy,
      });
      createOrder().then(orderId => {
        readOrder(orderId).then(before => {
          [null, 'invalid', undefined].forEach(signature => {
            cy.postKomojuWebhook(payload(orderId), { secret, signature })
              .its('status').should('eq', 401);
            expectUnchanged(orderId, before);
          });
        });
      });
    });
  });

  it('rejects missing, invalid and differently serialized signatures without changing the order', () => {
    createOrder().then(orderId => {
      const body = payload(orderId);
      readOrder(orderId).then(before => {
        [null, '', '0'.repeat(64)].forEach(signature => {
          cy.postKomojuWebhook(body, { signature }).its('status').should('eq', 401);
          expectUnchanged(orderId, before);
        });
        cy.task('signKomojuWebhook', {
          body: JSON.stringify(body),
          secret: 'test_webhook_secret',
        }, { log: false }).then(signature => {
          cy.postKomojuWebhook(JSON.stringify(body, null, 2), { signature })
            .its('status').should('eq', 401);
          expectUnchanged(orderId, before);
        });
      });
    });
  });

  ['bacs', '', 'komoju_', 'komojuexternal'].forEach(gateway => {
    it(`leaves orders with payment method ${JSON.stringify(gateway)} untouched for every handled status`, () => {
      createOrder(gateway).then(orderId => {
        readOrder(orderId).then(before => {
          ['authorized', 'captured', 'expired', 'cancelled', 'refunded'].forEach(status => {
            cy.postKomojuWebhook(payload(orderId, status)).its('status').should('eq', 200);
            expectUnchanged(orderId, before);
          });
        });
      });
    });
  });

  ['komoju', 'komoju_credit_card'].forEach(gateway => {
    it(`captures and refunds a ${gateway} order with signatures over the exact request bytes`, () => {
      createOrder(gateway).then(orderId => {
        cy.postKomojuWebhook(JSON.stringify(payload(orderId), null, 2))
          .its('status').should('eq', 200);
        readOrder(orderId).then(order => {
          expect(order.status).to.be.oneOf(['processing', 'completed']);
          expect(order.transactionId).to.equal(`payment_${orderId}`);
          expect(order.datePaid).not.to.equal(null);
          expect(order.meta.find(meta => meta.key === 'komoju_payment_id').value)
            .to.equal(`payment_${orderId}`);
          expect(order.notes.map(note => note.content).join('\n')).to.include('IPN payment captured');
        });

        cy.postKomojuWebhook(payload(orderId, 'refunded')).its('status').should('eq', 200);
        readOrder(orderId).then(order => {
          expect(order.status).to.equal('refunded');
          expect(order.notes.map(note => note.content).join('\n')).to.include('Payment refunded via IPN.');
        });
      });
    });
  });

  [null, ''].forEach(secret => {
    it(`authenticates with the legacy secret when the global option is ${secret === null ? 'absent' : 'empty'}`, () => {
      setOptions({
        komoju_woocommerce_webhook_secret: secret,
        woocommerce_komoju_settings: { webhookSecretToken: 'test_webhook_secret' },
      });
      createOrder('komoju').then(orderId => {
        cy.postKomojuWebhook(payload(orderId)).its('status').should('eq', 200);
        readOrder(orderId).its('transactionId').should('eq', `payment_${orderId}`);
      });
    });
  });

  it('uses the configured global secret instead of a different legacy secret', () => {
    setOptions({ woocommerce_komoju_settings: { webhookSecretToken: 'old_webhook_secret' } });
    createOrder().then(orderId => {
      readOrder(orderId).then(before => {
        cy.postKomojuWebhook(payload(orderId), { secret: 'old_webhook_secret' })
          .its('status').should('eq', 401);
        expectUnchanged(orderId, before);
      });
      cy.postKomojuWebhook(payload(orderId)).its('status').should('eq', 200);
      readOrder(orderId).its('transactionId').should('eq', `payment_${orderId}`);
    });
  });

  it('connects through one-click setup and preserves credentials and nonce after rejected replacements', () => {
    const credentials = {
      secret_key: 'sk_test_0123456789abcdef0123456789abcdef',
      publishable_key: 'pk_test_0123456789abcdef0123456789abcdef',
      webhook_secret: 'test_webhook_secret',
      merchant_name: 'Cypress Test Merchant',
    };
    const postSetup = body => cy.request({
      method: 'POST',
      url: '/?wc-api=WC_Gateway_Komoju',
      form: true,
      body,
      followRedirect: false,
      failOnStatusCode: false,
      log: false,
    });
    const expectConnected = body => readOptions().then(options => {
      expect(options.komoju_woocommerce_secret_key).to.equal(body.secret_key);
      expect(options.komoju_woocommerce_publishable_key).to.equal(body.publishable_key);
      expect(options.komoju_woocommerce_webhook_secret).to.equal(body.webhook_secret);
      expect(options.komoju_woocommerce_connected_merchant_name).to.equal(body.merchant_name);
      expect(options.komoju_woocommerce_nonce).to.equal(null);
    });
    const expectRedirect = response => {
      expect(response.status).to.equal(302);
      expect(response.headers.location).to.include('page=wc-settings&tab=komoju_settings');
    };

    setOptions({ komoju_woocommerce_webhook_secret: null });
    cy.signinToWordpress();
    cy.visit('/wp-admin/admin.php?page=wc-settings&tab=komoju_settings');
    cy.get('#mainform').should('include.text', 'Once signed into KOMOJU, you can select payment methods to use as WooCommerce gateways.');
    cy.get('a.komoju-setup').should('include.text', 'Sign into KOMOJU')
      .invoke('attr', 'href').then(href => {
        const nonce = new URL(href, Cypress.config('baseUrl')).searchParams.get('nonce');
        expect(nonce).to.be.a('string').and.not.be.empty;
        cy.clearAllCookies();
        readOptions().then(before => {
          postSetup({ ...credentials, nonce: 'wrong' }).then(response => {
            expect(response.status).to.equal(422);
            expect(response.body).to.include('Invalid nonce. Please try again.');
          });
          readOptions().should('deep.equal', before);
          postSetup({ secret_key: credentials.secret_key, nonce }).its('status').should('eq', 422);
          readOptions().should('deep.equal', before);
        });
        postSetup({ ...credentials, nonce }).then(expectRedirect);
        expectConnected(credentials);
        postSetup({ ...credentials, nonce }).then(response => {
          expect(response.status).to.equal(422);
          expect(response.body).to.include('Invalid nonce. Please try again.');
        });
        expectConnected(credentials);
      });

    const nonce = 'cypress_reconnect_nonce';
    setOptions({ komoju_woocommerce_nonce: nonce });
    const { secret_key, ...withoutSecretKey } = credentials;
    const { publishable_key, ...withoutPublishableKey } = credentials;
    const { webhook_secret, ...withoutWebhookSecret } = credentials;
    const invalidCredentials = [
      { secret_key: '', publishable_key: '', webhook_secret: '' },
      withoutPublishableKey,
      withoutWebhookSecret,
      { ...credentials, secret_key: '' },
      { ...credentials, secret_key: ' \t ' },
      { ...credentials, publishable_key: '' },
      { ...credentials, publishable_key: ' ' },
      { ...credentials, webhook_secret: '' },
      { ...credentials, webhook_secret: ' \t ' },
      { ...credentials, secret_key: ['sk_test_invalid'] },
      { ...credentials, publishable_key: ['pk_test_invalid'] },
      { ...credentials, webhook_secret: ['invalid'] },
    ];
    readOptions().then(before => {
      // Without secret_key, the endpoint routes the request through webhook authentication.
      postSetup({ ...withoutSecretKey, merchant_name: 'Other merchant', nonce }).its('status').should('eq', 401);
      readOptions().should('deep.equal', before);
      invalidCredentials.forEach(body => {
        postSetup({ ...body, merchant_name: 'Other merchant', nonce }).its('status').should('eq', 422);
        readOptions().should('deep.equal', before);
      });
    });

    const replacement = {
      ...credentials,
      secret_key: 'legacy-secret-key+/=',
      publishable_key: 'legacy-publishable-key+/=',
      webhook_secret: 'replacement_webhook_secret',
    };
    postSetup({ ...replacement, nonce }).then(expectRedirect);
    expectConnected(replacement);
    cy.signinToWordpress();
    cy.visit('/wp-admin/admin.php?page=wc-settings&tab=komoju_settings&section=api_settings');
    cy.get('#komoju_woocommerce_secret_key').should('have.value', '')
      .and('have.attr', 'placeholder', '••••••••••••••••');
    cy.get('#komoju_woocommerce_webhook_secret').should('have.value', '')
      .and('have.attr', 'placeholder', '••••••••••••••••');
  });
});
