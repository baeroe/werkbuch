package executor

import (
	"context"
	"log/slog"
	"sync"
	"time"

	"github.com/baeroe/werkbuch/runner/internal/client"
	"github.com/baeroe/werkbuch/runner/internal/protocol"
)

// lease keeps a run alive in werkbuch from the claim until werkbuch took its result: a heartbeat in the interval werkbuch
// names, also while the worktree is made, the setup runs and the result is delivered (the lease lasts 60 s, A474). It
// decides once why a run stops: canceled in werkbuch or on the machine, the time limit, an attempt werkbuch gave away,
// the end of the daemon. Its context ends with that decision, so preparation and setup stop, too.
type lease struct {
	x      *Executor
	e      *Execution
	parent context.Context
	ctx    context.Context
	cancel context.CancelFunc
	log    *slog.Logger

	once    sync.Once
	mu      sync.Mutex
	beating sync.Mutex // one heartbeat at a time: the confirmations of comments go once
	why     string
	decided chan struct{}
	quit    chan struct{}
	ended   chan struct{}
}

func newLease(parent context.Context, x *Executor, e *Execution, log *slog.Logger) *lease {
	ctx, cancel := context.WithCancel(parent)
	l := &lease{x: x, e: e, parent: parent, ctx: ctx, cancel: cancel, log: log, decided: make(chan struct{}), quit: make(chan struct{}), ended: make(chan struct{})}
	go l.loop()
	return l
}

// decide records why the run stops; the first reason wins.
func (l *lease) decide(reason string) {
	l.once.Do(func() {
		l.mu.Lock()
		l.why = reason
		l.mu.Unlock()
		l.log.Info("stopping the run", "reason", reason)
		l.cancel()
		close(l.decided)
	})
}

func (l *lease) reason() string {
	l.mu.Lock()
	defer l.mu.Unlock()
	return l.why
}

// stop ends the heartbeats (after the result).
func (l *lease) stop() {
	select {
	case <-l.quit:
	default:
		close(l.quit)
	}
	<-l.ended
	l.cancel()
}

func (l *lease) loop() {
	defer close(l.ended)
	run := l.e.Run
	deadline := run.Deadline(l.e.Started)
	limit := time.NewTimer(time.Until(deadline))
	defer limit.Stop()
	interval := l.x.heartbeat()
	beat := time.NewTimer(interval)
	defer beat.Stop()
	for {
		select {
		case <-l.quit:
			return
		case reason := <-l.e.stop:
			l.decide(reason)
		case <-l.parent.Done():
			l.decide(shutdown)
			return
		case <-limit.C:
			l.decide(protocol.TimedOut)
		case <-beat.C:
			a, err := l.beat(l.parent)
			switch {
			case client.Replaced(err) || client.Unauthorized(err):
				l.decide(replaced)
			case err != nil:
				l.log.Warn("heartbeat failed", "err", err)
			default:
				if a.Cancel {
					l.decide(protocol.Canceled)
				}
				if a.DeadlineAt != nil && !a.DeadlineAt.Equal(deadline) {
					deadline = *a.DeadlineAt
					limit.Reset(time.Until(deadline))
				}
				if a.HeartbeatSeconds > 0 {
					interval = time.Duration(a.HeartbeatSeconds) * time.Second
				}
			}
			beat.Reset(interval)
		}
	}
}

// beat sends one heartbeat. A steered CLI (WEBU-95) asks for the comments handed to the run, confirms the ones it wrote
// and writes the new ones into the session.
func (l *lease) beat(parent context.Context) (protocol.HeartbeatAnswer, error) {
	l.beating.Lock()
	defer l.beating.Unlock()
	box := l.e.steering()
	var steered []string
	if box != nil {
		steered = box.pending()
	}
	ctx, cancel := context.WithTimeout(parent, 20*time.Second)
	defer cancel()
	a, err := l.x.Client.Heartbeat(ctx, l.e.Run.ID, l.e.Run.Attempt, l.x.Report(), box != nil, steered)
	if err == nil && box != nil {
		box.done(steered)
		box.deliver(a.Steer)
		if len(a.Steer) > 0 {
			l.log.Info("comments handed to the run", "count", len(a.Steer))
		}
	}
	return a, err
}

// confirm sends the confirmations still open before the result: werkbuch makes a correction of what it thinks the
// run never took.
func (l *lease) confirm(ctx context.Context) {
	if box := l.e.steering(); box != nil && len(box.pending()) > 0 {
		if _, err := l.beat(ctx); err != nil {
			l.log.Warn("confirming the comments failed", "err", err)
		}
	}
}
