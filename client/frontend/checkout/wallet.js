/* A local wallet uses the same Woo checkout, stock validation, taxes and order creation as the cart. */
( () => {
	const config = window.wcslWallet;
	if (!config) return;
	const ns = 'woocommerce-subscriptions-lite';
	const widget = document.createElement('section');
	const button = document.createElement('button');
	button.type = 'button'; button.className = 'button'; button.textContent = config.button;
	widget.appendChild(button);
	const text = document.createElement('p'); text.innerHTML = config.disclosure; widget.appendChild(text);
	const check = document.createElement('input'); check.type = 'checkbox';
	if (config.checkbox) {
		const label = document.createElement('label'); label.innerHTML = config.checkboxLabel; label.prepend(check); widget.appendChild(label);
	}
	const status = document.createElement('p'); status.setAttribute('role', 'status'); widget.appendChild(status);
	const dialog = document.createElement('dialog'); dialog.setAttribute('aria-label',config.review);
	document.body.appendChild(dialog);
	const product = config.surface === 'product-express';
	const checkout = config.surface === 'checkout-express';
	const mount = () => {
		const anchor = product ? document.querySelector('.wc-subscriptions-lite-plan-picker') : checkout ? document.querySelector('.wc-block-components-checkout-place-order-button, #place_order') : document.querySelector('.wc-block-cart__submit, .wc-proceed-to-checkout');
		if (!anchor) return;
		const show = product ? !anchor.querySelector('select')?.disabled && !anchor.querySelector('.wc-subscriptions-lite-plan-picker__body')?.hidden : Boolean(document.querySelector('.wcsl-renewal-summary'));
		if (!show) { if (widget.isConnected) widget.remove(); return; }
		if (!widget.isConnected) anchor.insertAdjacentElement(product ? 'afterend' : 'beforebegin',widget);
	};
	new MutationObserver(mount).observe(document.body,{childList:true,subtree:true,attributes:true,attributeFilter:['disabled','hidden']});
	document.addEventListener('change', event => {
		if (event.target === check || event.target.matches('[name="wcsl_accept"]')) {
			const other = event.target === check ? document.querySelector('[name="wcsl_accept"]') : check;
			if (other && other.checked !== event.target.checked) { other.checked = event.target.checked; other.dispatchEvent(new Event('change',{bubbles:true})); }
		}
	});
	mount();
	let nonce = '';
	async function api(path, body) {
		const response = await fetch(config.api + path, {method:body ? 'POST' : 'GET', credentials:'same-origin', headers:{'Content-Type':'application/json','X-WP-Nonce':config.nonce,Nonce:nonce},body:body ? JSON.stringify(body):undefined});
		nonce = response.headers.get('Nonce') || nonce;
		const result = await response.json();
		if (!response.ok) throw Error(result.message);
		return result;
	}
	button.onclick = async () => {
		if (config.checkbox && !check.checked) { status.textContent = config.required; check.focus(); return; }
		status.textContent = ''; button.disabled = true;
		try {
			let cart = await api('cart');
			if (product) {
				const form = widget.closest('form.cart');
				const id = Number(form.querySelector('[name="variation_id"]')?.value || form.querySelector('[name="add-to-cart"]')?.value);
				const plan = Number(form.querySelector('[name="_wcsl_selling_plan_id"]').value);
				const quantity = Number(form.querySelector('[name="quantity"]')?.value || 1);
				if (cart.items.length) {
					if (cart.items.length !== 1 || cart.items[0].id !== id || cart.items[0].quantity !== quantity || cart.items[0].extensions[ns]?.plan_id !== plan) throw Error(config.cartError);
				} else {
					cart = await api('cart/add-item', {id, quantity,extensions:{[ns]:{plan_id:plan}}});
				}
			}
			const terms = cart.extensions[ns]?.wallet?.[config.surface];
			if (!terms || cart.errors?.length) throw Error(cart.errors?.[0]?.message || config.cartError);
			dialog.replaceChildren();
			const title = document.createElement('h2'); title.textContent=config.review; dialog.appendChild(title);
			const summary=document.createElement('div'); summary.innerHTML=terms.summary; dialog.appendChild(summary);
			const amount = document.createElement('p'); amount.textContent = config.total+' '+new Intl.NumberFormat(undefined,{style:'currency',currency:cart.totals.currency_code}).format(Number(cart.totals.total_price)/10**cart.totals.currency_minor_unit); dialog.appendChild(amount);
			const disclosure=document.createElement('p'); disclosure.innerHTML=terms.disclosure; dialog.appendChild(disclosure);
			const confirm=document.createElement('button'); confirm.textContent=config.confirm; confirm.className='button'; dialog.appendChild(confirm);
			const cancel=document.createElement('button'); cancel.textContent=config.cancel; cancel.onclick=()=>dialog.close(); dialog.appendChild(cancel);
			confirm.onclick=async () => {
				confirm.disabled=true;
				try {
					const result=await api('checkout',{billing_address:cart.billing_address,shipping_address:cart.shipping_address,payment_method:config.gateway,payment_data:[{key:'wc-'+config.gateway+'-payment-token',value:String(config.token)}],extensions:{[ns]:{surface:config.surface,proof:terms.proof,checked:config.checkbox && check.checked}}});
					if (!result.payment_result?.redirect_url) throw Error(config.cartError);
					location.assign(result.payment_result.redirect_url);
				} catch(error) { dialog.close(); status.textContent=error.message; }
			};
			dialog.showModal();
		} catch(error) { status.textContent=error.message; } finally { button.disabled=false; }
	};
} )();
