package executor

import (
	"io"
	"sync"

	"github.com/baeroe/werkbuch/runner/internal/adapters"
	"github.com/baeroe/werkbuch/runner/internal/protocol"
)

// inbox is the standard input of a steered run (WEBU-95): the prompt first, then the comments werkbuch hands to the run
// through the heartbeat, each once. At a result that comes after the CLI took every message written it closes
// standard input, so the CLI ends; a message the CLI has not taken yet starts another turn and its result is awaited.
// A comment that comes after the close is not written (werkbuch makes a correction of it). The IDs written wait to be
// confirmed with the next heartbeat.
type inbox struct {
	mu        sync.Mutex
	w         io.WriteCloser
	message   func(string) []byte
	written   int
	closed    bool
	over      bool // the last result came: later output changes nothing
	seen      map[string]bool
	confirmed []string // written, not yet confirmed to werkbuch
}

func newInbox(w io.WriteCloser, prompt string, message func(string) []byte) *inbox {
	b := &inbox{w: w, message: message, seen: map[string]bool{}}
	b.mu.Lock()
	b.write(prompt)
	b.mu.Unlock()
	return b
}

// write sends one message; the lock is held.
func (b *inbox) write(text string) bool {
	if b.closed {
		return false
	}
	if _, err := b.w.Write(b.message(text)); err != nil {
		b.closeLocked()
		return false
	}
	b.written++
	return true
}

func (b *inbox) closeLocked() {
	if !b.closed {
		b.closed = true
		b.w.Close()
	}
}

// deliver writes the comments it has not written yet.
func (b *inbox) deliver(steers []protocol.Steer) {
	b.mu.Lock()
	defer b.mu.Unlock()
	for _, s := range steers {
		if b.seen[s.ID] {
			continue
		}
		if !b.write(adapters.SteerText(s)) {
			return
		}
		b.seen[s.ID] = true
		b.confirmed = append(b.confirmed, s.ID)
	}
}

// answered tells the CLI gave a result after taking `taken` messages: with every message taken standard input closes
// and the run ends.
func (b *inbox) answered(taken int) bool {
	b.mu.Lock()
	defer b.mu.Unlock()
	if taken >= b.written && !b.closed {
		b.closeLocked()
		b.over = true
	}
	return b.over
}

// ended tells the last result came.
func (b *inbox) ended() bool {
	b.mu.Lock()
	defer b.mu.Unlock()
	return b.over
}

// close ends standard input (the CLI ended or stops).
func (b *inbox) close() {
	b.mu.Lock()
	b.closeLocked()
	b.mu.Unlock()
}

// pending are the IDs to confirm with the next heartbeat.
func (b *inbox) pending() []string {
	b.mu.Lock()
	defer b.mu.Unlock()
	return append([]string(nil), b.confirmed...)
}

// done drops the IDs werkbuch took.
func (b *inbox) done(ids []string) {
	b.mu.Lock()
	defer b.mu.Unlock()
	b.confirmed = b.confirmed[len(ids):]
}
