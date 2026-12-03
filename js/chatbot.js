// Enhanced Modern Chatbot Functionality
(function() {
    'use strict';
    
    // Local variables to prevent conflicts
    let chatHistory = [];
    const chatbotWidget = document.getElementById('chatbot-widget');
    const historyStorageKey = 'posAssistantHistory:' + (chatbotWidget ? chatbotWidget.dataset.userId : 'guest');
    try {
        const savedHistory = JSON.parse(sessionStorage.getItem(historyStorageKey) || '[]');
        if (Array.isArray(savedHistory)) {
            chatHistory = savedHistory
                .filter(message => message
                    && ['user', 'bot'].includes(message.type)
                    && typeof message.message === 'string')
                .slice(-20);
        }
    } catch (error) {
        console.warn('Saved assistant conversation could not be restored:', error);
    }
    let isTyping = false;
    let isExpanded = false;
    
    // Make functions global so they can be called from HTML
    window.toggleChatbot = toggleChatbot;
    window.quickQuery = quickQuery;
    window.sendMessage = sendMessage;
    window.clearChat = clearChat;

function toggleChatbot() {
    const fab = document.getElementById('chatbot-fab');
    const container = document.getElementById('chatbot-container');
    
    if (!isExpanded) {
        // Expand chatbot
        fab.classList.add('active');
        container.classList.add('active');
        isExpanded = true;
        
        // Focus input after animation
        setTimeout(() => {
            const input = document.getElementById('chatbot-input');
            if (input) input.focus();
        }, 400);
        
        // Auto-scroll to bottom
        setTimeout(() => {
            const messagesDiv = document.getElementById('chatbot-messages');
            if (messagesDiv) {
                messagesDiv.scrollTop = messagesDiv.scrollHeight;
            }
        }, 100);
    } else {
        // Collapse chatbot
        fab.classList.remove('active');
        container.classList.remove('active');
        isExpanded = false;
    }
}

function quickQuery(query) {
    // Ensure chatbot is expanded first
    if (!isExpanded) {
        toggleChatbot();
        // Wait for expansion animation
        setTimeout(() => {
            document.getElementById('chatbot-input').value = query;
            sendMessage();
        }, 500);
    } else {
        document.getElementById('chatbot-input').value = query;
        sendMessage();
    }
}

async function sendMessage() {
    const input = document.getElementById('chatbot-input');
    const query = input.value.trim();
    
    if (!query || isTyping) return;
    
    // Add to chat history
    chatHistory.push({ type: 'user', message: query, timestamp: new Date() });
    saveChatHistory();
    
    // Show user message
    addMessage(query, 'user');
    input.value = '';
    
    // Show typing indicator
    showTyping();
    isTyping = true;
    
    // Send to backend
    try {
        const chatbotWidget = document.getElementById('chatbot-widget');
        const response = await fetch('ai/chatbot_engine.php', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-Token': chatbotWidget ? chatbotWidget.dataset.csrfToken : ''
            },
            body: JSON.stringify({ 
                query,
                history: chatHistory.slice(-8).map(message => ({
                    type: message.type,
                    message: message.message
                }))
            })
        });
        
        const data = await response.json();
        if (!response.ok) {
            throw new Error(data.error || 'The assistant could not process your request.');
        }
        
        // Add to chat history
        const messageMetadata = {
            sources: Array.isArray(data.sources) ? data.sources : [],
            report: data.report === true
        };
        chatHistory.push({
            type: 'bot',
            message: data.response,
            timestamp: new Date(),
            sources: messageMetadata.sources,
            report: messageMetadata.report
        });
        saveChatHistory();
        
        // Simulate realistic typing delay based on response length
        const typingDelay = Math.min(Math.max(data.response.length * 20, 800), 3000);
        
        setTimeout(() => {
            hideTyping();
            addMessage(data.response, 'bot', messageMetadata);
            isTyping = false;
            
            // Auto-suggest follow-up actions based on response type
            if (data.suggestions && data.suggestions.length > 0) {
                showSmartSuggestions(data.suggestions);
            } else {
                suggestFollowUp(query, data.response);
            }
        }, typingDelay);
    } catch (error) {
        hideTyping();
        isTyping = false;
        addMessage(error.message || 'Sorry, I encountered an error. Please try again. 🔧', 'bot');
        console.error('Chatbot error:', error);
    }
}

function showTyping() {
    document.getElementById('typing-indicator').style.display = 'flex';
    const messagesDiv = document.getElementById('chatbot-messages');
    messagesDiv.scrollTop = messagesDiv.scrollHeight;
}

function hideTyping() {
    document.getElementById('typing-indicator').style.display = 'none';
}

function addMessage(text, type, metadata = {}) {
    const messagesDiv = document.getElementById('chatbot-messages');
    const messageDiv = document.createElement('div');
    messageDiv.className = type === 'user' ? 'user-message' : 'ai-message';
    
    if (type === 'bot') {
        const avatar = document.createElement('div');
        avatar.className = 'message-avatar';
        avatar.innerHTML = '<i class="bi bi-cpu"></i>';
        messageDiv.appendChild(avatar);
        
        const contentDiv = document.createElement('div');
        contentDiv.className = 'message-content';
        
        const bubbleDiv = document.createElement('div');
        bubbleDiv.className = 'message-bubble ai-bubble';
        bubbleDiv.innerHTML = formatBotMessage(text, metadata.sources || []);
        contentDiv.appendChild(bubbleDiv);
        
        messageDiv.appendChild(contentDiv);
        
        // Add timestamp
        const timeDiv = document.createElement('div');
        timeDiv.className = 'message-time';
        timeDiv.style.cssText = 'font-size: 11px; color: #94a3b8; margin-top: 4px; text-align: left;';
        timeDiv.textContent = new Date().toLocaleTimeString([], {hour: '2-digit', minute:'2-digit'});
        contentDiv.appendChild(timeDiv);

        if (metadata.report) {
            const printButton = document.createElement('button');
            printButton.type = 'button';
            printButton.className = 'suggestion-chip';
            printButton.textContent = 'Print / Save as PDF';
            printButton.addEventListener('click', function() {
                printReport(text);
            });
            contentDiv.appendChild(printButton);
        }
    } else {
        const avatar = document.createElement('div');
        avatar.className = 'message-avatar';
        avatar.innerHTML = '<i class="bi bi-person-fill"></i>';
        messageDiv.appendChild(avatar);
        
        const contentDiv = document.createElement('div');
        contentDiv.className = 'message-content';
        
        const bubbleDiv = document.createElement('div');
        bubbleDiv.className = 'message-bubble user-bubble';
        bubbleDiv.textContent = text;
        contentDiv.appendChild(bubbleDiv);
        
        messageDiv.appendChild(contentDiv);
        
        // Add timestamp
        const timeDiv = document.createElement('div');
        timeDiv.className = 'message-time';
        timeDiv.style.cssText = 'font-size: 11px; color: rgba(255,255,255,0.8); margin-top: 4px; text-align: right;';
        timeDiv.textContent = new Date().toLocaleTimeString([], {hour: '2-digit', minute:'2-digit'});
        contentDiv.appendChild(timeDiv);
    }
    
    messagesDiv.appendChild(messageDiv);
    messagesDiv.scrollTop = messagesDiv.scrollHeight;
    
    // Add entrance animation
    messageDiv.style.opacity = '0';
    messageDiv.style.transform = 'translateY(10px)';
    setTimeout(() => {
        messageDiv.style.transition = 'all 0.3s ease';
        messageDiv.style.opacity = '1';
        messageDiv.style.transform = 'translateY(0)';
    }, 50);
}

function escapeHtml(text) {
    return String(text).replace(/[&<>"']/g, function(character) {
        return {
            '&': '&amp;',
            '<': '&lt;',
            '>': '&gt;',
            '"': '&quot;',
            "'": '&#39;'
        }[character];
    });
}

function formatBotMessage(text, sources = []) {
    // Search-provider titles and snippets are external input; render as text, not HTML.
    text = escapeHtml(text);

    text = text.replace(/https?:\/\/[^\s<]+/g, function(url) {
        return '<a href="' + url + '" target="_blank" rel="noopener noreferrer" style="word-break:break-all;">' + url + '</a>';
    });

    sources.forEach(source => {
        if (!source || !/^S\d+$/.test(String(source.id || ''))) return;
        let safeUrl;
        try {
            const parsedUrl = new URL(source.url);
            if (!['http:', 'https:'].includes(parsedUrl.protocol)) return;
            safeUrl = escapeHtml(parsedUrl.href);
        } catch (error) {
            return;
        }
        const citation = '[' + source.id + ']';
        const citationLink = '<a href="' + safeUrl + '" target="_blank" rel="noopener noreferrer">'
            + citation + '</a>';
        text = text.replace(new RegExp('\\[' + source.id + '\\]', 'g'), citationLink);
    });

    text = text.replace(/^#{1,3}\s+(.+)$/gm, '<strong>$1</strong>');
    text = text.replace(/\*\*(.*?)\*\*/g, '<strong>$1</strong>');

    // Convert line breaks to <br>
    text = text.replace(/\n/g, '<br>');
    
    // Convert bullet points to styled list
    if (text.includes('•')) {
        const lines = text.split('<br>');
        let formatted = '';
        let inList = false;
        
        lines.forEach(line => {
            if (line.trim().startsWith('•')) {
                if (!inList) {
                    formatted += '<ul style="margin: 8px 0; padding-left: 20px; list-style: none;">';
                    inList = true;
                }
                formatted += '<li style="margin: 4px 0; position: relative; padding-left: 16px;"><span style="position: absolute; left: 0; color: #667eea;">•</span>' + line.replace('•', '').trim() + '</li>';
            } else {
                if (inList) {
                    formatted += '</ul>';
                    inList = false;
                }
                formatted += line + '<br>';
            }
        });
        
        if (inList) formatted += '</ul>';
        return formatted;
    }
    
    // Add action buttons for certain responses
    if (text.includes('reservation code:') || text.includes('RES-')) {
        const reservationMatch = text.match(/RES-[\w\-]+/);
        if (reservationMatch) {
            text += `<div style="margin-top: 12px;">
                <button onclick="quickQuery('my reservations')" style="
                    background: linear-gradient(135deg, #3b82f6, #2563eb);
                    color: white;
                    border: none;
                    border-radius: 12px;
                    padding: 8px 16px;
                    font-size: 12px;
                    cursor: pointer;
                    transition: all 0.3s ease;
                " onmouseover="this.style.transform='translateY(-1px)'" onmouseout="this.style.transform='translateY(0)'">
                    <i class="bi bi-list"></i> View All Reservations
                </button>
            </div>`;
        }
    }
    
    return text;
}

function showSmartSuggestions(suggestions) {
    renderSuggestions(suggestions, 'Smart suggestions:');
}

function renderSuggestions(suggestions, heading) {
    const safeSuggestions = Array.isArray(suggestions)
        ? suggestions.filter(suggestion => typeof suggestion === 'string').slice(0, 5)
        : [];
    if (!safeSuggestions.length) return;

    setTimeout(() => {
        const messagesDiv = document.getElementById('chatbot-messages');
        const suggestionDiv = document.createElement('div');
        suggestionDiv.className = 'input-suggestions';
        suggestionDiv.style.cssText = 'margin: 16px 24px; padding: 0;';

        const headingDiv = document.createElement('div');
        headingDiv.style.cssText = 'font-size: 12px; color: #64748b; margin-bottom: 8px;';
        headingDiv.textContent = heading;
        suggestionDiv.appendChild(headingDiv);

        safeSuggestions.forEach(suggestion => {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'suggestion-chip';
            button.textContent = suggestion;
            button.addEventListener('click', () => quickQuery(suggestion));
            suggestionDiv.appendChild(button);
        });

        messagesDiv.appendChild(suggestionDiv);
        messagesDiv.scrollTop = messagesDiv.scrollHeight;
    }, 1000);
}

function printReport(text) {
    const reportWindow = window.open('', '_blank');
    if (!reportWindow) {
        alert('Allow pop-ups for this POS site to print or save the report as a PDF.');
        return;
    }

    reportWindow.document.open();
    reportWindow.document.write(
        '<!doctype html><html><head><meta charset="utf-8"><title>POS Research Report</title>' +
        '<style>body{font:15px/1.6 Arial,sans-serif;max-width:900px;margin:40px auto;padding:0 24px;color:#111}' +
        'pre{white-space:pre-wrap;overflow-wrap:anywhere;font:inherit}h1{font-size:22px}@media print{body{margin:0}}</style>' +
        '</head><body><h1>POS Business Research Report</h1><pre>' + escapeHtml(text) + '</pre></body></html>'
    );
    reportWindow.document.close();
    reportWindow.focus();
    setTimeout(() => reportWindow.print(), 250);
}

function saveChatHistory() {
    try {
        sessionStorage.setItem(historyStorageKey, JSON.stringify(chatHistory.slice(-20)));
    } catch (error) {
        console.warn('Assistant conversation could not be saved in this browser session:', error);
    }
}

function suggestFollowUp(userQuery, botResponse) {
    // Smart follow-up suggestions based on context
    const suggestions = [];
    
    if (userQuery.toLowerCase().includes('low stock')) {
        suggestions.push('Show me suppliers for these products');
        suggestions.push('What are the reorder levels?');
    } else if (userQuery.toLowerCase().includes('top selling')) {
        suggestions.push('Show recent sales');
        suggestions.push('What categories sell best?');
    } else if (botResponse.includes('reservation code')) {
        suggestions.push('My reservations');
        suggestions.push('Cancel a reservation');
    } else if (userQuery.toLowerCase().includes('search')) {
        suggestions.push('Check stock levels');
        suggestions.push('Reserve this product');
    }
    
    if (suggestions.length > 0) {
        renderSuggestions(suggestions, 'You might also want to:');
    }
}

function clearChat() {
    if (confirm('Clear all chat messages?')) {
        const messagesDiv = document.getElementById('chatbot-messages');
        // Keep only the welcome message
        const welcomeMessage = messagesDiv.querySelector('.message-group');
        messagesDiv.innerHTML = '';
        if (welcomeMessage) {
            messagesDiv.appendChild(welcomeMessage);
        }
        chatHistory = [];
        try {
            sessionStorage.removeItem(historyStorageKey);
        } catch (error) {
            console.warn('Saved assistant conversation could not be cleared:', error);
        }
    }
}

// Enhanced keyboard shortcuts and accessibility
document.addEventListener('keydown', function(e) {
    const input = document.getElementById('chatbot-input');
    
    // Ctrl/Cmd + K to open chatbot
    if ((e.ctrlKey || e.metaKey) && e.key === 'k') {
        e.preventDefault();
        if (!isExpanded) {
            toggleChatbot();
        }
        if (input) input.focus();
    }
    
    // Escape to close chatbot
    if (e.key === 'Escape') {
        if (isExpanded) {
            toggleChatbot();
        }
    }
    
    // Arrow up to recall last message
    if (e.key === 'ArrowUp' && input === document.activeElement && input.value === '') {
        const lastUserMessage = chatHistory.filter(msg => msg.type === 'user').pop();
        if (lastUserMessage) {
            input.value = lastUserMessage.message;
            e.preventDefault();
        }
    }
    
    // Ctrl + Enter to send message
    if ((e.ctrlKey || e.metaKey) && e.key === 'Enter' && input === document.activeElement) {
        sendMessage();
        e.preventDefault();
    }
});

// Initialize chatbot
document.addEventListener('DOMContentLoaded', function() {
    const fab = document.getElementById('chatbot-fab');
    const container = document.getElementById('chatbot-container');
    
    // Ensure initial state is collapsed
    if (fab && container) {
        fab.classList.remove('active');
        container.classList.remove('active');
        isExpanded = false;
    }

    chatHistory.forEach(message => {
        addMessage(message.message, message.type, {
            sources: Array.isArray(message.sources) ? message.sources : [],
            report: message.report === true
        });
    });
    
    // Add input suggestions
    const input = document.getElementById('chatbot-input');
    if (input) {
        const suggestions = [
            'Show low stock products',
            'What are today\'s sales?',
            'Search for laptops',
            'Top selling products',
            'My reservations',
            'Inventory value',
            'Out of stock items'
        ];
        
        let currentSuggestion = 0;
        input.addEventListener('focus', function() {
            if (!this.value) {
                this.placeholder = suggestions[currentSuggestion];
                currentSuggestion = (currentSuggestion + 1) % suggestions.length;
            }
        });
        
        // Add dynamic suggestions
        input.addEventListener('input', function() {
            const value = this.value.toLowerCase();
            const suggestionsContainer = document.getElementById('input-suggestions');
            
            if (value.length > 2) {
                const matchingSuggestions = suggestions.filter(s => 
                    s.toLowerCase().includes(value) && s.toLowerCase() !== value
                ).slice(0, 3);
                
                if (matchingSuggestions.length > 0) {
                    suggestionsContainer.innerHTML = matchingSuggestions
                        .map(s => `<button onclick="quickQuery('${s}')" class="suggestion-chip">${s}</button>`)
                        .join('');
                } else {
                    suggestionsContainer.innerHTML = '';
                }
            } else {
                suggestionsContainer.innerHTML = '';
            }
        });
    }
    
    // Monitor connection status
    function updateConnectionStatus(isOnline) {
        const statusElement = document.querySelector('.ai-status');
        if (statusElement) {
            const indicator = statusElement.querySelector('.status-indicator');
            if (isOnline) {
                statusElement.innerHTML = '<div class="status-indicator"></div>AI Online';
                if (indicator) indicator.style.background = '#4ade80';
            } else {
                statusElement.innerHTML = '<div class="status-indicator" style="background: #ef4444;"></div>AI Offline';
            }
        }
    }
    
    // Check connection periodically
    // Light check every 2 minutes, skipped while the tab is hidden (saves data on slow/public links).
    let connectionCheckInterval = setInterval(() => {
        if (document.hidden) return;
        const chatbotWidget = document.getElementById('chatbot-widget');
        fetch('ai/chatbot_engine.php', { 
            method: 'POST', 
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-Token': chatbotWidget ? chatbotWidget.dataset.csrfToken : ''
            },
            body: JSON.stringify({ query: 'ping' })
        })
        .then(response => response.ok ? updateConnectionStatus(true) : updateConnectionStatus(false))
        .catch(() => updateConnectionStatus(false));
    }, 120000); // every 2 minutes
    
    // Cleanup on page unload
    window.addEventListener('beforeunload', function() {
        if (connectionCheckInterval) {
            clearInterval(connectionCheckInterval);
        }
    });
});

})(); // End of IIFE