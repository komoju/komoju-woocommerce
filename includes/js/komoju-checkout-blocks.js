const KomojuPaymentModule = (() => {
    const { useEffect, useCallback, useRef, useState, createElement } = window.wp.element;

    function registerPaymentMethod(paymentMethod) {
        const name = `${paymentMethod.id}`
        const settings = window.wc.wcSettings.getSetting(`${name}_data`, {});
        const description = window.wp.htmlEntities.decodeEntities(window.wp.i18n.__(settings.description, 'komoju_woocommerce'));
        let descriptionDiv = null;
        if (description) {
            descriptionDiv = createElement('div',
                {
                    id: `${name}_description`,
                    style: { display: 'none', alignItems: 'center', justifyContent: 'center', width: '100%' }
                },
                description
            );
        }

        const label = createElement('div', {
            style: { display: 'flex', alignItems: 'center', justifyContent: 'space-between', width: '95%', flexWrap: 'wrap' }
        },
            createElement('span', { style: { width: 'auto' } }, window.wp.htmlEntities.decodeEntities(settings.title || window.wp.i18n.__('title', 'komoju_woocommerce'))),
            settings.icon ?
                createElement('img', {
                    src: settings.icon,
                    alt: settings.title || 'Payment Method Icon',
                    style: { display: 'flex', alignItems: 'center', justifyContent: 'center', marginLeft: '10px' }
                }) : null,
            descriptionDiv
        );

        const KomojuComponent = ({ activePaymentMethod, emitResponse, eventRegistration, billing, checkoutStatus }) => {
            const { onPaymentSetup } = eventRegistration;
            const komojuFieldEnabledMethods = ['komoju_credit_card', 'komoju_konbini', 'komoju_bank_transfer']
            const [session, setSession] = useState(settings.session);
            const [generation, setGeneration] = useState(0);
            const fieldsSession = JSON.parse(session || 'null');
            const amount = billing?.cartTotal?.value;
            const currency = billing?.currency?.code;
            const calculating = checkoutStatus?.isCalculating ?? true;
            const currentTotal = useRef({ revision: 0 });
            const context = `${activePaymentMethod}:${amount}:${currency}:${calculating}`;
            if (currentTotal.current.context !== context) currentTotal.current.revision++;
            Object.assign(currentTotal.current, { amount, currency, calculating, context });
            const matchesTotal = fieldsSession?.amount === amount && fieldsSession?.currency === currency;

            useEffect(() => {
                if (!settings.inlineFields || !komojuFieldEnabledMethods.includes(paymentMethod.id) || paymentMethod.id !== activePaymentMethod || calculating || matchesTotal) return;
                let obsolete = false;
                const controller = new AbortController();
                fetch(window.komojuFieldsSession.url, {
                    method: 'POST',
                    credentials: 'same-origin',
                    signal: controller.signal,
                    body: new URLSearchParams({ nonce: window.komojuFieldsSession.nonce, payment_method: name }),
                }).then(async response => {
                    if (!response.ok) throw new Error('Unable to refresh payment fields');
                    const result = await response.json();
                    if (!result.success || !result.data?.id || result.data.amount !== amount || result.data.currency !== currency) {
                        throw new Error('Checkout total changed');
                    }
                    if (!obsolete) setSession(JSON.stringify(result.data));
                }).catch(() => {
                    // Keep the old session; the submit guard below will reject it.
                });
                return () => { obsolete = true; controller.abort(); };
            }, [activePaymentMethod, amount, currency, calculating, matchesTotal]);

            const testModeNotice = settings.testMode
                ? createElement('p', {
                    style: { color: '#666', fontSize: '12px', marginBottom: '8px' }
                }, settings.testModeMessage)
                : null;

            useEffect(() => {
                if (paymentMethod.id != activePaymentMethod) return;

                const komojuField = document.querySelector(`komoju-fields[payment-type='${paymentMethod.paymentType}']`);
                if (komojuFieldEnabledMethods.includes(paymentMethod.id) && komojuField) komojuField.style.display = 'block';
                const descriptionElement = document.getElementById(`${name}_description`);
                if (descriptionElement) descriptionElement.style.display = 'block';

                const unsubscribe = onPaymentSetup(async () => {
                    if (paymentMethod.id != activePaymentMethod) return;
                    if (!komojuFieldEnabledMethods.includes(paymentMethod.id)) return;
                    if (!settings.inlineFields) return;

                    const revision = currentTotal.current.revision;
                    const matchesCurrentTotal = () => !currentTotal.current.calculating &&
                        fieldsSession?.amount === currentTotal.current.amount && fieldsSession?.currency === currentTotal.current.currency;
                    if (!komojuField || typeof komojuField.submit !== 'function' ||
                        komojuField.session?.id !== fieldsSession?.id || !matchesCurrentTotal()) {
                        return {
                            type: emitResponse.responseTypes.ERROR,
                            message: 'There was an error',
                        };
                    }

                    function submitFields(fields) {
                        return new Promise((resolve, reject) => {
                            fields.addEventListener("komoju-invalid", reject);
                            fields.submit().then(token => {
                                fields.removeEventListener("komoju-invalid", reject);
                                if (token?.id) {
                                    resolve(token);
                                } else {
                                    reject({
                                        detail: {
                                            errors: [
                                                { message: "Token not found" }
                                            ]
                                        }
                                    });
                                }
                            }).catch(error => {
                                fields.removeEventListener("komoju-invalid", reject);
                                reject(error);
                            });
                        });
                    }

                    try {
                        const token = await submitFields(komojuField);
                        if (currentTotal.current.revision !== revision || !matchesCurrentTotal() || !komojuField.isConnected) {
                            setGeneration(value => value + 1);
                            return { type: emitResponse.responseTypes.ERROR, message: 'Checkout total changed. Please try again.' };
                        }
                        return {
                            type: emitResponse.responseTypes.SUCCESS,
                            meta: {
                                paymentMethodData: {
                                    komoju_payment_token: token.id,
                                    komoju_fields_session_id: fieldsSession.id
                                },
                            },
                        };
                    } catch (e) {
                        const errorMessage = e.detail && e.detail.errors && e.detail.errors.length > 0
                            ? e.detail.errors[0].message
                            : "Unknown error occurred";
                        return {
                            type: emitResponse.responseTypes.ERROR,
                            message: errorMessage
                        };
                    }
                });

                return () => {
                    if (komojuField) komojuField.style.display = 'none';
                    if (descriptionElement) descriptionElement.style.display = 'none';
                    unsubscribe();
                };
            }, [
                activePaymentMethod,
                session,
                generation,
                onPaymentSetup,
                emitResponse.responseTypes.ERROR,
                emitResponse.responseTypes.SUCCESS
            ]);

            const komojuFields = 
                settings.inlineFields
                    ? createElement('komoju-fields', {
                    // Fields caches tokens, so changing the session must replace the element.
                    'key': `${fieldsSession?.id}:${generation}`,
                    'token': '',
                    'name': 'komoju_payment_token',
                    'komoju-api': settings.komojuApi,
                    'publishable-key': settings.publishableKey,
                    'session': session,
                    'payment-type': settings.paymentType,
                    'locale': settings.locale,
                    style: { display: 'none' },
                })
                : null;

            return createElement('div', null, testModeNotice, komojuFields);
        };

        const Block_Gateway = {
            name: name,
            label: label,
            content: createElement(KomojuComponent, null),
            edit: createElement(KomojuComponent, null),
            canMakePayment: () => true,
            ariaLabel: settings.title || 'Payment Method',
            supports: {
                features: settings.supports || ['products'],
            },
        };
        window.wc.wcBlocksRegistry.registerPaymentMethod(Block_Gateway);
    }

    return {
        init: () => {
            const paymentMethodData = window.wc.wcSettings.getSetting('paymentMethodData', {});
            Object.values(paymentMethodData).forEach(registerPaymentMethod);
        }
    };
})();

KomojuPaymentModule.init();
