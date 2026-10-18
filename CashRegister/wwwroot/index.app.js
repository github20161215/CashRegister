let products = [];
let cart = [];

// 页面加载后，向 C# 请求商品数据
window.addEventListener('DOMContentLoaded', () => {
    window.chrome.webview.postMessage({ action: 'loadProducts' });
});

// 接收 C# 发来的消息
window.chrome.webview.addEventListener('message', (event) => {
    const msg = event.data;
    if (msg.action === 'renderProducts') {
        products = msg.data;
        renderProducts();
    } else if (msg.action === 'checkoutResult') {
        if (msg.data.Success) {
            alert('结算成功！单号：' + msg.data.SaleId);
            cart = [];
            renderCart();
        } else {
            alert('结算失败：' + msg.data.Message);
        }
    }
});

// 渲染商品列表
function renderProducts() {
    const container = document.getElementById('productList');
    container.innerHTML = '';
    products.forEach(p => {
        const card = document.createElement('div');
        card.className = 'product-card';
        card.innerHTML = `<div class="Name">${p.Name}</div><div class="Price">${p.Price} 元</div>`;
        card.onclick = () => addToCart(p);
        container.appendChild(card);
    });
}

// 加入购物车
function addToCart(product) {
    const existing = cart.find(item => item.Name === product.Name);
    if (existing) {
        existing.Qty++;
    } else {
        cart.push({ Name: product.Name, Price: product.Price, Qty: 1 });
    }
    renderCart();
}

// 渲染购物车
function renderCart() {
    const container = document.getElementById('cartList');
    container.innerHTML = '';
    let total = 0;
    cart.forEach(item => {
        const div = document.createElement('div');
        div.className = 'cart-item';
        div.innerHTML = `
            <span class="name">${item.Name}</span>
            <span class="qty">x${item.Qty}</span>
            <span class="price">${(item.Price * item.Qty).toFixed(2)}</span>
        `;
        container.appendChild(div);
        total += item.Price * item.Qty;
    });
    document.getElementById('totalAmount').textContent = total.toFixed(2);
}

// 结算
document.getElementById('btnCheckout').onclick = () => {
    if (cart.length === 0) { alert('购物车为空'); return; }
    let total = cart.reduce((sum, item) => sum + item.Price * item.Qty, 0);

    //console.log('购物车内容：', cart);
    //console.log('总价：', total);

    window.chrome.webview.postMessage({
        action: 'checkout',
        data: { Items: cart, TotalAmount: total }
    });
};

// 清空
document.getElementById('btnClear').onclick = () => {
    cart = [];
    renderCart();
};

function goToAdmin() {
    window.chrome.webview.postMessage({ action: 'goToAdmin' });
}