//! A delay that doubles after each failure, up to a limit, for reconnecting.

use std::time::Duration;

pub struct Backoff {
    next: Duration,
    limit: Duration,
}

impl Backoff {
    pub fn new(limit: Duration) -> Self {
        Self {
            next: Duration::from_secs(1),
            limit,
        }
    }

    /// The delay before the next try.
    #[allow(clippy::should_implement_trait)]
    pub fn next(&mut self) -> Duration {
        let delay = self.next;
        self.next = (self.next * 2).min(self.limit);

        delay
    }

    /// A connection that worked for a while starts the delays over.
    pub fn reset(&mut self) {
        self.next = Duration::from_secs(1);
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn reconnecting_waits_longer_each_time_up_to_a_limit() {
        let mut backoff = Backoff::new(Duration::from_secs(5));

        assert_eq!(
            (0..5).map(|_| backoff.next().as_secs()).collect::<Vec<_>>(),
            vec![1, 2, 4, 5, 5]
        );

        backoff.reset();
        assert_eq!(backoff.next().as_secs(), 1);
    }
}
