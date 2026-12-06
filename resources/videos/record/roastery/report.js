/** Revenue from a list of orders, in cents. */
export function revenue(orders) {
    return orders.reduce((sum, order) => sum + order.total_cents, 0);
}
