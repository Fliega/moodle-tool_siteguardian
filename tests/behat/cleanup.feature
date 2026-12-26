@tool @tool_siteguardian @javascript
Feature: Look at a site and clean it up
  In order to keep a site small and safe
  As an administrator
  I need to see what is wasted and remove it after a preview

  Scenario: Scan the site and remove old draft files after a preview
    Given 2 old draft files exist
    When I log in as "admin"
    And I navigate to "Server > Site Guardian" in site administration
    Then I should see "No scan yet."
    When I press "Scan now"
    And I am on the "tool_siteguardian > Files" page
    Then I should see "Old draft files"
    When I click on "Preview" "button" in the "Old draft files" "list_item"
    Then I should see "Items: 2" in the "Old draft files" "dialogue"
    When I click on "Cancel" "button" in the "Old draft files" "dialogue"
    And I click on "Preview" "button" in the "Old draft files" "list_item"
    And I click on "Run now" "button" in the "Old draft files" "dialogue"
    And I am on the "tool_siteguardian > Log" page
    Then I should see "Old draft files"
    And I should see "Preview" in the ".siteguardian-table" "css_element"

  Scenario: Look at every tab
    Given I log in as "admin"
    And I run the scheduled task "\tool_siteguardian\task\daily_hygiene_scan"
    When I am on the "tool_siteguardian > Files" page
    And I click on "Courses" "link" in the ".siteguardian-subtabs" "css_element"
    Then I should see "Policies"
    When I follow "Upgrade"
    Then I should see "Site Guardian"
    And I follow "Tasks"
    And I follow "Rights"
    Then I should see "All far-reaching rights"
    When I click on "Monitoring and log" "link" in the ".siteguardian-tabs" "css_element"
    And I click on "Log" "link" in the ".siteguardian-subtabs" "css_element"
    Then I should see "Nothing was done yet."

  Scenario: Find a failed task and start it again
    Given the task "core\task\cache_cron_task" has failed with "Disk is full"
    And I am on the "tool_siteguardian > Tasks" page logged in as "admin"
    When I should see "Disk is full"
    And I click on "Try again" "button" in the "Disk is full" "table_row"
    And I click on "Try again" "button" in the "Try again" "dialogue"
    Then "Try again" "button" should not exist in the "Disk is full" "table_row"
