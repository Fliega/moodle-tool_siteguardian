@tool @tool_siteguardian @javascript
Feature: Follow the state of the site and connect monitoring
  In order to notice problems before learners do
  As an administrator
  I need one overview that leads to each problem

  Background:
    Given the following "users" exist:
      | username | firstname | lastname |
      | viewer   | Vera      | Viewer   |
    And the following "roles" exist:
      | name   | shortname | context_system |
      | Looker | looker    | 1              |
    And the following "permission overrides" exist:
      | capability             | permission | role   | contextlevel | reference |
      | tool/siteguardian:view | Allow      | looker | System       |           |
    And the following "role assigns" exist:
      | user   | role   | contextlevel | reference |
      | viewer | looker | System       |           |
    And I run the scheduled task "\tool_siteguardian\task\daily_hygiene_scan"

  Scenario: The overview leads to the place where a problem is solved
    Given I am on the "tool_siteguardian > Overview" page logged in as "admin"
    Then I should see "What to do next"
    When I click on "Open \"Rights\"" "link" in the "[data-region='siteguardian']" "css_element"
    Then I should see "Open points on this page"
    And "Accept as reviewed" "button" should exist

  Scenario: Approve the configuration
    Given I am on the "tool_siteguardian > Upgrade" page logged in as "admin"
    And I should see "No configuration was approved yet"
    When I press "Approve present configuration"
    And I click on "Approve present configuration" "button" in the "Approve present configuration" "dialogue"
    Then I should not see "No configuration was approved yet"

  Scenario: Create and delete the token for metrics
    Given I am on the "tool_siteguardian > Monitoring" page logged in as "admin"
    When I press "Create new token"
    Then "[data-region='siteguardian-token']:not(.d-none)" "css_element" should exist
    When I reload the page
    Then "[data-region='siteguardian-token']:not(.d-none)" "css_element" should not exist
    When I press "Delete token"
    And I click on "Delete token" "button" in the "Delete token" "dialogue"
    Then "Delete token" "button" should not exist

  Scenario: A person who may only look cannot change the connections
    Given I am on the "tool_siteguardian > Monitoring" page logged in as "viewer"
    Then I should see "Metrics for Prometheus"
    And "Create new token" "button" should not exist
    When I am on the "tool_siteguardian > Upgrade" page
    Then "Approve present configuration" "button" should not exist
